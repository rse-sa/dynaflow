<?php

namespace RSE\DynaFlow\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use RSE\DynaFlow\Concerns\HasRegisteredQueryScopes;
use RSE\DynaFlow\Database\Factories\DynaflowInstanceFactory;
use RSE\DynaFlow\Enums\DynaflowStatus;

/**
 * @property \Illuminate\Contracts\Auth\Authenticatable|\App\Models\User $triggeredBy
 */
#[UseFactory(DynaflowInstanceFactory::class)]
class DynaflowInstance extends Model
{
    use HasFactory;
    use HasRegisteredQueryScopes;

    protected $fillable = [
        'dynaflow_id',
        'started_dynaflow_id',
        'model_type',
        'model_id',
        'status',
        'triggered_by_type',
        'triggered_by_id',
        'data',
        'metadata',
        'current_step_id',
        'step_started_at',
        'completed_at',
        'cancelled_at',
        'metadata',
    ];

    protected $casts = [
        'metadata'        => 'json',
        'step_started_at' => 'datetime',
        'completed_at'    => 'datetime',
        'cancelled_at'    => 'datetime',
    ];

    /**
     * `started_dynaflow_id` is the definition the instance started on. It is
     * set once and never changes, even when `dynaflow_id` is moved to a newer
     * version. Repair scripts that really need to change it go through DB::table().
     */
    protected static function booted(): void
    {
        static::creating(function (self $instance): void {
            $instance->started_dynaflow_id ??= $instance->dynaflow_id;
        });

        static::updating(function (self $instance): void {
            if ($instance->isDirty('started_dynaflow_id') && $instance->getOriginal('started_dynaflow_id') !== null) {
                throw new \RuntimeException(
                    'dynaflow_instances.started_dynaflow_id is immutable once set and cannot be updated.'
                );
            }
        });
    }

    public function dynaflow(): BelongsTo
    {
        return $this->belongsTo(Dynaflow::class);
    }

    public function startedDynaflow(): BelongsTo
    {
        return $this->belongsTo(Dynaflow::class, 'started_dynaflow_id');
    }

    public function model(): MorphTo
    {
        return $this->morphTo();
    }

    public function triggeredBy(): MorphTo
    {
        return $this->morphTo();
    }

    public function currentStep(): BelongsTo
    {
        return $this->belongsTo(DynaflowStep::class, 'current_step_id');
    }

    public function executions(): HasMany
    {
        return $this->hasMany(dynaflowStepExecutionModel())->orderBy('executed_at');
    }

    public function stepInstances(): HasMany
    {
        return $this->hasMany(dynaflowStepInstanceModel(), 'dynaflow_instance_id');
    }

    /**
     * Record that the instance now sits on $step. Called by the engine on
     * every move it makes; code that moves `current_step_id` by hand should
     * call it too (or write its own row, e.g. with `migrated_from_step_instance_id`).
     */
    public function openStepInstance(DynaflowStep $step, mixed $startedAt = null): DynaflowStepInstance
    {
        return $this->stepInstances()->create([
            'dynaflow_step_id' => $step->id,
            'started_at'       => $startedAt ?? now(),
        ]);
    }

    /**
     * Close the current open step row, if any.
     */
    public function closeOpenStepInstance(mixed $closedAt = null): void
    {
        $this->stepInstances()
            ->whereNull('closed_at')
            ->latest('started_at')
            ->first()
            ?->update(['closed_at' => $closedAt ?? now()]);
    }

    public function dynaflowData(): HasOne
    {
        return $this->hasOne(dynaflowDataModel());
    }

    /**
     * Opaque tenant identifier carried by queued jobs so a consumer app's
     * JobTenantResolver can wrap job execution in the right context.
     * Dynaflow has no concept of a tenant — this is a hook, not a column.
     * Consumer apps override this in their model subclass.
     */
    public function tenantContext(): mixed
    {
        return null;
    }

    public function scopePending(Builder $builder): Builder
    {
        return $builder->where('status', DynaflowStatus::PENDING->value);
    }

    public function scopeCompleted(Builder $builder): Builder
    {
        return $builder->whereIn('status', DynaflowStatus::getSuccessStatuses());
    }

    public function scopeApproved(Builder $builder): Builder
    {
        return $builder->whereIn('status', DynaflowStatus::getSuccessStatuses());
    }

    public function scopeRejected(Builder $builder): Builder
    {
        return $builder->whereIn('status', [
            DynaflowStatus::REJECTED->value,
            DynaflowStatus::AUTO_REJECTED->value,
        ]);
    }

    public function scopeTerminated(Builder $builder): Builder
    {
        return $builder->whereIn('status', DynaflowStatus::getFailureStatuses());
    }

    public function scopeAutoApproved(Builder $builder): Builder
    {
        return $builder->where('status', DynaflowStatus::AUTO_APPROVED->value);
    }

    public function scopeCancelled(Builder $builder): Builder
    {
        return $builder->where('status', DynaflowStatus::CANCELLED->value);
    }

    public function scopeWithTopic(Builder $builder, string $topic): Builder
    {
        return $builder->whereRelation('dynaflow', 'topic', $topic);
    }

    public function scopeClosed(Builder $builder): Builder
    {
        return $builder->where('status', '!=', DynaflowStatus::PENDING->value);
    }

    public function isPending(): bool
    {
        return $this->status === DynaflowStatus::PENDING->value;
    }

    public function isClosed(): bool
    {
        return !$this->isPending();
    }

    public function isCompleted(): bool
    {
        return DynaflowStatus::isSuccessful($this->status);
    }

    public function isApproved(): bool
    {
        return $this->isCompleted();
    }

    public function isRejected(): bool
    {
        return in_array($this->status, [
            DynaflowStatus::REJECTED->value,
            DynaflowStatus::AUTO_REJECTED->value,
        ]);
    }

    public function isTerminated(): bool
    {
        return DynaflowStatus::isFailure($this->status);
    }

    public function isCancelled(): bool
    {
        return $this->status === DynaflowStatus::CANCELLED->value;
    }

    public function isAutoApproved(): bool
    {
        return $this->status === DynaflowStatus::AUTO_APPROVED->value;
    }

    public function isAutoRejected(): bool
    {
        return $this->status === DynaflowStatus::AUTO_REJECTED->value;
    }
}
