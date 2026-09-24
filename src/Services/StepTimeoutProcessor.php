<?php

namespace RSE\DynaFlow\Services;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RSE\DynaFlow\Contracts\JobTenantResolver;
use RSE\DynaFlow\Enums\DynaflowStatus;
use RSE\DynaFlow\Events\StepExpired;
use RSE\DynaFlow\Models\DynaflowInstance;
use RSE\DynaFlow\Models\DynaflowStep;

/**
 * Enforces step time limits stored in step metadata:
 *
 * - `max_duration_to_reject` (hours): cancel the workflow as auto_rejected
 * - `max_duration_to_accept` (hours): advance as auto_approved to
 *   `timeout_route` (a step key) or the step's only allowed transition
 *
 * Reject wins when both have passed. Time counts from `step_started_at`.
 * Safe to run repeatedly: each instance is locked and re-checked first.
 */
class StepTimeoutProcessor
{
    public const OUTCOME_REJECT = 'reject';

    public const OUTCOME_ACCEPT = 'accept';

    public const SKIPPED = 'skipped';

    protected static ?Closure $actorResolver = null;

    protected static ?Closure $handler = null;

    public function __construct(
        protected DynaflowEngine $engine,
        protected JobTenantResolver $tenants,
    ) {}

    /**
     * Pick who is recorded as the actor: fn (DynaflowInstance $instance, DynaflowStep $step) => $user.
     * Defaults to the user who triggered the instance.
     */
    public static function resolveActorUsing(?Closure $callback): void
    {
        static::$actorResolver = $callback;
    }

    /**
     * Replace the default handling: fn (DynaflowInstance $instance, DynaflowStep $step, string $outcome) => void.
     * Runs inside the locking transaction.
     */
    public static function handleUsing(?Closure $callback): void
    {
        static::$handler = $callback;
    }

    /**
     * @return array{expired: int, rejected: int, accepted: int, skipped: int}
     */
    public function process(bool $dryRun = false, ?Closure $onExpired = null): array
    {
        $stats = ['expired' => 0, 'rejected' => 0, 'accepted' => 0, 'skipped' => 0];

        $this->candidates()->chunkById(100, function ($instances) use ($dryRun, $onExpired, &$stats) {
            foreach ($instances as $candidate) {
                $result = $this->tenants->runInTenantContext(
                    $candidate->tenantContext(),
                    fn () => $this->handle($candidate->getKey(), $dryRun, $onExpired)
                );

                if ($result === null) {
                    continue;
                }

                $stats['expired']++;

                if (! $dryRun) {
                    $stats[match ($result) {
                        self::OUTCOME_REJECT => 'rejected',
                        self::OUTCOME_ACCEPT => 'accepted',
                        default              => 'skipped',
                    }]++;
                }
            }
        });

        return $stats;
    }

    /**
     * Pending instances sitting on a step that has a time limit. Scans across
     * tenants; each instance is then handled inside its own tenant context.
     */
    protected function candidates(): Builder
    {
        $stepIds = DynaflowStep::query()
            ->withoutGlobalScopes()
            ->where(fn (Builder $q) => $q
                ->whereNotNull('metadata->max_duration_to_reject')
                ->orWhereNotNull('metadata->max_duration_to_accept'))
            ->pluck('id');

        return dynaflowInstanceModel()::query()
            ->withoutGlobalScopes()
            ->where('status', DynaflowStatus::PENDING->value)
            ->whereIn('current_step_id', $stepIds);
    }

    /**
     * The outcome due for the instance right now, or null if not expired.
     */
    public function outcomeFor(DynaflowInstance $instance, DynaflowStep $step): ?string
    {
        $hours = (int) ($instance->step_started_at ?? $instance->created_at)->diffInHours(now(), true);

        return match (true) {
            $step->shouldAutoReject($hours) => self::OUTCOME_REJECT,
            $step->shouldAutoAccept($hours) => self::OUTCOME_ACCEPT,
            default                         => null,
        };
    }

    /**
     * Lock, re-check and handle one instance. Returns null when it's not
     * expired, 'skipped' when it's expired but could not be handled, or the
     * outcome applied (the due outcome on a dry run).
     */
    protected function handle(int|string $instanceId, bool $dryRun = false, ?Closure $onExpired = null): ?string
    {
        return DB::transaction(function () use ($instanceId, $dryRun, $onExpired) {
            $query    = dynaflowInstanceModel()::query();
            $instance = ($dryRun ? $query : $query->lockForUpdate())->find($instanceId);
            $step     = $instance?->currentStep;

            if (! $instance?->isPending() || ! $step || ! ($outcome = $this->outcomeFor($instance, $step))) {
                return null;
            }

            $onExpired && $onExpired($instance, $step, $outcome);

            if ($dryRun) {
                return $outcome;
            }

            event(new StepExpired($instance, $step, $outcome));

            if (static::$handler) {
                (static::$handler)($instance, $step, $outcome);

                return $outcome;
            }

            $actor = $this->actorFor($instance, $step);

            if ($actor === null) {
                Log::warning('Dynaflow timeout skipped: no actor', ['instance_id' => $instance->id, 'step_key' => $step->key]);

                return self::SKIPPED;
            }

            return $outcome === self::OUTCOME_REJECT
                ? $this->reject($instance, $step, $actor)
                : $this->accept($instance, $step, $actor);
        });
    }

    protected function reject(DynaflowInstance $instance, DynaflowStep $step, mixed $actor): string
    {
        $this->engine->cancelWorkflow(
            instance: $instance,
            user: $actor,
            decision: DynaflowStatus::AUTO_REJECTED->value,
            notes: 'Automatically rejected: step exceeded its maximum duration',
        );

        return self::OUTCOME_REJECT;
    }

    protected function accept(DynaflowInstance $instance, DynaflowStep $step, mixed $actor): string
    {
        $target = $this->acceptTarget($step);

        if (! $target) {
            Log::warning('Dynaflow timeout skipped: no single accept route', ['instance_id' => $instance->id, 'step_key' => $step->key]);

            return self::SKIPPED;
        }

        $this->engine->transitionTo(
            instance: $instance,
            targetStep: $target,
            user: $actor,
            decision: DynaflowStatus::AUTO_APPROVED->value,
            notes: 'Automatically approved: step exceeded its maximum duration',
            authorize: false,
        );

        return self::OUTCOME_ACCEPT;
    }

    protected function acceptTarget(DynaflowStep $step): ?DynaflowStep
    {
        $transitions = $step->allowedTransitions()->get();

        if ($route = $step->getMetadata('timeout_route')) {
            return $transitions->firstWhere('key', $route);
        }

        return $transitions->count() === 1 ? $transitions->first() : null;
    }

    protected function actorFor(DynaflowInstance $instance, DynaflowStep $step): mixed
    {
        return static::$actorResolver
            ? (static::$actorResolver)($instance, $step)
            : $instance->triggeredBy;
    }
}
