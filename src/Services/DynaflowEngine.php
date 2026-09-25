<?php

namespace RSE\DynaFlow\Services;

use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use RSE\DynaFlow\DynaflowHookManager;
use RSE\DynaFlow\DynaflowLogger;
use RSE\DynaFlow\Enums\BypassMode;
use RSE\DynaFlow\Enums\DynaflowStatus;
use RSE\DynaFlow\Events\DynaflowCancelled;
use RSE\DynaFlow\Events\DynaflowCompleted;
use RSE\DynaFlow\Events\DynaflowStarted;
use RSE\DynaFlow\Events\StepAwaitingAssignee;
use RSE\DynaFlow\Events\StepTransitioned;
use RSE\DynaFlow\Exceptions\StepActivationLoopException;
use RSE\DynaFlow\Models\Dynaflow;
use RSE\DynaFlow\Models\DynaflowInstance;
use RSE\DynaFlow\Models\DynaflowStep;
use RSE\DynaFlow\Models\DynaflowStepExecution;
use RSE\DynaFlow\Notifications\DynaflowStepNotification;
use RSE\DynaFlow\Support\DynaflowContext;

class DynaflowEngine
{
    /**
     * Tracks (instance_id:step_id) pairs currently being activated.
     * Used by activateStep() to detect and throw on recursive re-entry.
     *
     * @var array<string, bool>
     */
    protected array $activatingSteps = [];

    public function __construct(
        protected DynaflowValidator $validator,
        protected DynaflowHookManager $hookManager,
        protected ?AutoStepExecutor $autoStepExecutor = null,
        protected ?DynaflowLogger $logger = null
    ) {
        // Auto-resolve if not injected (for backward compatibility)
        $this->autoStepExecutor ??= app(AutoStepExecutor::class);
        $this->logger ??= app(DynaflowLogger::class);
    }

    /**
     * @throws \Throwable
     */
    public function trigger(string $topic, string $action, ?Model $model, array $data, $user, array $metadata = []): mixed
    {
        $this->logger->debug('Trigger requested', [
            'topic'    => $topic,
            'action'   => $action,
            'model_id' => $model?->getKey(),
            'user_id'  => $user->getKey(),
        ]);

        $workflow = $this->resolveWorkflow($topic, $action, $model, $data, $user);

        if (! $workflow) {
            $this->logger->debug('No workflow — applying directly', ['topic' => $topic, 'action' => $action]);

            return $this->applyDirectly($topic, $action, $model, $data, $user, $metadata);
        }

        $this->logger->debug('Workflow resolved', ['workflow_id' => $workflow->id, 'workflow' => $workflow->name]);

        if ($this->validator->shouldBypassDynaflow($workflow, $user)) {
            $bypassMode = $workflow->getBypassMode();
            $this->logger->debug('Bypass detected', ['mode' => $bypassMode, 'user_id' => $user->getKey()]);

            return match ($bypassMode) {
                BypassMode::DIRECT_COMPLETE->value => $this->triggerWithDirectComplete($workflow, $model, $data, $user, $metadata),
                BypassMode::AUTO_FOLLOW->value     => $this->triggerWithAutoFollow($workflow, $model, $data, $user, $metadata),
                BypassMode::CUSTOM_STEPS->value    => $this->triggerWithCustomSteps($workflow, $model, $data, $user, $metadata),
                default                            => $this->applyDirectly($topic, $action, $model, $data, $user, $metadata),
            };
        }

        // Check field-based filtering (monitored_fields / ignored_fields)
        if ($model && $model->exists && $action === 'update') {
            if (! $this->shouldTriggerBasedOnFields($workflow, $model, $data)) {
                $this->logger->debug('Trigger skipped: field filter', ['topic' => $topic, 'action' => $action]);

                return $this->applyDirectly($topic, $action, $model, $data, $user, $metadata);
            }
        }

        // Run beforeTrigger hooks - can skip workflow by returning false
        if (! $this->hookManager->runBeforeTriggerHooks($workflow, $model, $data, $user)) {
            $this->logger->debug('Trigger skipped: beforeTrigger returned false', ['topic' => $topic, 'action' => $action]);

            return $this->applyDirectly($topic, $action, $model, $data, $user, $metadata);
        }

        return DB::transaction(function () use ($workflow, $model, $data, $user, $metadata) {
            // Check for duplicates only if model exists
            if ($model && $model->exists) {
                $duplicateInstance = $this->validator->getActiveDuplicateInstance($workflow, $model);

                if ($duplicateInstance) {
                    $this->cancelWorkflow(
                        instance: $duplicateInstance,
                        user: $user,
                        decision: 'cancelled_on_duplicate',
                        notes: 'Superseded by new instance',
                        context: ['status' => DynaflowStatus::CANCELLED->value],
                    );
                }
            }

            $instanceModel = dynaflowInstanceModel();
            $instance      = $instanceModel::create([
                'dynaflow_id'       => $workflow->id,
                'model_type'        => $model?->getMorphClass(),
                'model_id'          => $model?->getKey(),
                'status'            => DynaflowStatus::PENDING->value,
                'triggered_by_type' => $user->getMorphClass(),
                'triggered_by_id'   => $user->getKey(),
                'current_step_id'   => $workflow->steps->first()?->id,
                'step_started_at'   => now(),
                'metadata'          => $metadata,
            ]);

            $this->logger->debug('Instance created', [
                'instance_id'     => $instance->id,
                'first_step_key'  => $workflow->steps->first()?->key,
            ]);

            $dataModel = dynaflowDataModel();
            $dataModel::create([
                'dynaflow_instance_id' => $instance->id,
                'data'                 => $data,
                'applied'              => false,
            ]);

            $this->hookManager->runAfterTriggerHooks($workflow, $instance, $model, $user);

            event(new DynaflowStarted($instance));

            // Get the first step
            $firstStep = $workflow->steps->first();

            if ($firstStep) {
                $instance->openStepInstance($firstStep, $instance->step_started_at);

                $this->logger->debug('Step activated', ['instance_id' => $instance->id, 'step_key' => $firstStep->key]);
                $this->activateStep($instance, $firstStep, $user);
            }

            return $instance->fresh();
        });
    }

    /**
     * Trigger workflow with direct completion (bypass mode: direct_complete)
     * Jump directly to final step, create single execution record
     *
     * @throws \Throwable
     */
    protected function triggerWithDirectComplete(
        Dynaflow $workflow,
        ?Model $model,
        array $data,
        mixed $user,
        array $metadata = []
    ): DynaflowInstance {
        return DB::transaction(function () use ($workflow, $model, $data, $user, $metadata) {
            // Cancel duplicates
            if ($model && $model->exists) {
                $duplicate = $this->validator->getActiveDuplicateInstance($workflow, $model);
                $duplicate?->update(['status' => DynaflowStatus::CANCELLED->value, 'cancelled_at' => now()]);
                $duplicate?->closeOpenStepInstance();
            }

            // Get final step
            $finalStep = $workflow->steps()->where('is_final', true)->first();
            if (! $finalStep) {
                throw new Exception("Workflow '" . $workflow->name . "' has no final step for direct_complete mode");
            }

            // Create instance
            $instanceModel = dynaflowInstanceModel();
            $instance      = $instanceModel::create([
                'dynaflow_id'       => $workflow->id,
                'model_type'        => $model?->getMorphClass(),
                'model_id'          => $model?->getKey(),
                'status'            => DynaflowStatus::PENDING->value,
                'triggered_by_type' => $user->getMorphClass(),
                'triggered_by_id'   => $user->getKey(),
                'current_step_id'   => $finalStep->id,
                'step_started_at'   => now(),
                'metadata'          => $metadata,
            ]);

            $dataModel = dynaflowDataModel();
            $dataModel::create([
                'dynaflow_instance_id' => $instance->id,
                'data'                 => $data,
                'applied'              => false,
            ]);

            event(new DynaflowStarted($instance));

            $instance->openStepInstance($finalStep, $instance->step_started_at);

            // Create context for final step
            $ctx = new DynaflowContext(
                instance: $instance,
                targetStep: $finalStep,
                decision: DynaflowStatus::AUTO_APPROVED->value,
                user: $user,
                sourceStep: null,
                execution: null,
                notes: 'Auto-approved via bypass (direct_complete)',
                data: [],
                isBypassed: true
            );

            // Run beforeTransitionTo hooks (can block)
            if (! $this->hookManager->runBeforeTransitionToHooks($ctx)) {
                throw new Exception("Bypass blocked by beforeTransitionTo hook for step '" . $finalStep->key . "'");
            }

            // Create execution record
            $stepExecutionModel = dynaflowStepExecutionModel();
            $execution = $stepExecutionModel::create([
                'dynaflow_instance_id' => $instance->id,
                'dynaflow_step_id'     => $finalStep->id,
                'executed_by_type'     => $user->getMorphClass(),
                'executed_by_id'       => $user->getKey(),
                'decision'             => DynaflowStatus::AUTO_APPROVED->value,
                'note'                 => 'Auto-approved via bypass (direct_complete)',
                'bypassed'             => true,
                'duration'             => 0,
                'execution_started_at' => now(),
                'executed_at'          => now(),
            ]);

            $ctx->execution = $execution;

            // Run afterTransitionTo hooks
            $this->hookManager->runAfterTransitionToHooks($ctx);

            // Complete workflow
            $this->completeWorkflow($instance, $ctx);

            return $instance;
        });
    }

    /**
     * Trigger workflow with auto-follow (bypass mode: auto_follow)
     * Follow complete linear workflow path step-by-step
     *
     * @throws \Throwable
     */
    protected function triggerWithAutoFollow(
        Dynaflow $workflow,
        ?Model $model,
        array $data,
        mixed $user,
        array $metadata = []
    ): DynaflowInstance {
        return DB::transaction(function () use ($workflow, $model, $data, $user, $metadata) {
            // Validate workflow is linear
            if (! $workflow->isLinear()) {
                throw new Exception(
                    "Workflow '" . $workflow->name . "' has branching paths. " .
                    'Cannot use auto_follow mode. Use custom_steps mode instead.'
                );
            }

            // Cancel duplicates
            if ($model && $model->exists) {
                $duplicate = $this->validator->getActiveDuplicateInstance($workflow, $model);
                $duplicate?->update(['status' => DynaflowStatus::CANCELLED->value, 'cancelled_at' => now()]);
                $duplicate?->closeOpenStepInstance();
            }

            // Build linear path
            $firstStep = $workflow->steps()->orderBy('order')->first();
            $stepPath  = $this->buildLinearPath($firstStep);

            if (empty($stepPath)) {
                throw new Exception("Workflow '" . $workflow->name . "' has no steps");
            }

            // Create instance
            $instanceModel = dynaflowInstanceModel();
            $instance      = $instanceModel::create([
                'dynaflow_id'       => $workflow->id,
                'model_type'        => $model?->getMorphClass(),
                'model_id'          => $model?->getKey(),
                'status'            => DynaflowStatus::PENDING->value,
                'triggered_by_type' => $user->getMorphClass(),
                'triggered_by_id'   => $user->getKey(),
                'current_step_id'   => $firstStep->id,
                'step_started_at'   => now(),
                'metadata'          => $metadata,
            ]);

            $dataModel = dynaflowDataModel();
            $dataModel::create([
                'dynaflow_instance_id' => $instance->id,
                'data'                 => $data,
                'applied'              => false,
            ]);

            event(new DynaflowStarted($instance));

            // bypass keeps current_step_id on the first step; completeWorkflow() closes this row
            $instance->openStepInstance($firstStep, $instance->step_started_at);

            // Execute each step with hooks
            $previousStep  = null;
            $lastExecution = null;

            foreach ($stepPath as $step) {
                // Create context for this step
                $ctx = new DynaflowContext(
                    instance: $instance,
                    targetStep: $step,
                    decision: DynaflowStatus::AUTO_APPROVED->value,
                    user: $user,
                    sourceStep: $previousStep,
                    execution: null,
                    notes: 'Auto-approved via bypass (auto_follow)',
                    data: [],
                    isBypassed: true
                );

                // Run beforeTransitionTo hooks (can block)
                if (! $this->hookManager->runBeforeTransitionToHooks($ctx)) {
                    throw new Exception("Bypass blocked by beforeTransitionTo hook for step '" . $step->key . "'");
                }

                // Run onTransition hooks if there's a source step (from -> to)
                if ($previousStep) {
                    if (! $this->hookManager->runTransitionHooks($ctx)) {
                        throw new Exception("Bypass blocked by onTransition hook: '" . $previousStep->key . "' -> '" . $step->key . "'");
                    }
                }

                // Create execution record
                $stepExecutionModel = dynaflowStepExecutionModel();
                $execution = $stepExecutionModel::create([
                    'dynaflow_instance_id' => $instance->id,
                    'dynaflow_step_id'     => $step->id,
                    'executed_by_type'     => $user->getMorphClass(),
                    'executed_by_id'       => $user->getKey(),
                    'decision'             => DynaflowStatus::AUTO_APPROVED->value,
                    'note'                 => 'Auto-approved via bypass (auto_follow)',
                    'bypassed'             => true,
                    'duration'             => 0,
                    'execution_started_at' => now(),
                    'executed_at'          => now(),
                ]);

                $ctx->execution = $execution;

                // Run afterTransitionTo hooks
                $this->hookManager->runAfterTransitionToHooks($ctx);

                $previousStep  = $step;
                $lastExecution = $execution;
            }

            // Get final step for completion (last step in path)
            $finalStep = collect($stepPath)->last();
            $ctx       = new DynaflowContext(
                instance: $instance,
                targetStep: $finalStep,
                decision: DynaflowStatus::AUTO_APPROVED->value,
                user: $user,
                sourceStep: null,
                execution: $lastExecution,
                notes: 'Auto-approved via bypass (auto_follow)',
                data: [],
                isBypassed: true
            );

            $this->completeWorkflow($instance, $ctx);

            return $instance;
        });
    }

    /**
     * Trigger workflow with custom steps (bypass mode: custom_steps)
     * Follow developer-specified steps from metadata
     *
     * @throws \Throwable
     */
    protected function triggerWithCustomSteps(
        Dynaflow $workflow,
        ?Model $model,
        array $data,
        mixed $user,
        array $metadata = []
    ): DynaflowInstance {
        return DB::transaction(function () use ($workflow, $model, $data, $user, $metadata) {
            $customStepKeys = $workflow->getBypassSteps();

            if (empty($customStepKeys)) {
                throw new Exception(
                    "Workflow '" . $workflow->name . "' uses custom_steps mode but no steps defined in metadata.bypass.steps"
                );
            }

            // Resolve step keys to actual steps
            $steps = [];
            foreach ($customStepKeys as $stepKey) {
                $step = $workflow->steps()->where('key', $stepKey)->first();
                if (! $step) {
                    throw new Exception("Step '" . $stepKey . "' not found in workflow '" . $workflow->name . "'");
                }
                $steps[] = $step;
            }

            // Validate final step is included
            $lastStep = end($steps);
            if (! $lastStep->is_final) {
                throw new Exception(
                    'Last step in metadata.bypass.steps must be a final step. ' .
                    "Got '" . $lastStep->key . "' which is not final."
                );
            }

            // Cancel duplicates
            if ($model && $model->exists) {
                $duplicate = $this->validator->getActiveDuplicateInstance($workflow, $model);
                $duplicate?->update(['status' => DynaflowStatus::CANCELLED->value, 'cancelled_at' => now()]);
                $duplicate?->closeOpenStepInstance();
            }

            // Create instance
            $instanceModel = dynaflowInstanceModel();
            $instance      = $instanceModel::create([
                'dynaflow_id'       => $workflow->id,
                'model_type'        => $model?->getMorphClass(),
                'model_id'          => $model?->getKey(),
                'status'            => DynaflowStatus::PENDING->value,
                'triggered_by_type' => $user->getMorphClass(),
                'triggered_by_id'   => $user->getKey(),
                'current_step_id'   => $steps[0]->id,
                'step_started_at'   => now(),
                'metadata'          => $metadata,
            ]);

            $dataModel = dynaflowDataModel();
            $dataModel::create([
                'dynaflow_instance_id' => $instance->id,
                'data'                 => $data,
                'applied'              => false,
            ]);

            event(new DynaflowStarted($instance));

            // bypass keeps current_step_id on the first step; completeWorkflow() closes this row
            $instance->openStepInstance($steps[0], $instance->step_started_at);

            // Execute each custom step with hooks
            $previousStep  = null;
            $lastExecution = null;

            foreach ($steps as $step) {
                // Create context for this step
                $ctx = new DynaflowContext(
                    instance: $instance,
                    targetStep: $step,
                    decision: DynaflowStatus::AUTO_APPROVED->value,
                    user: $user,
                    sourceStep: $previousStep,
                    execution: null,
                    notes: 'Auto-approved via bypass (custom_steps)',
                    data: [],
                    isBypassed: true
                );

                // Run beforeTransitionTo hooks (can block)
                if (! $this->hookManager->runBeforeTransitionToHooks($ctx)) {
                    throw new Exception("Bypass blocked by beforeTransitionTo hook for step '" . $step->key . "'");
                }

                // Run onTransition hooks if there's a source step (from -> to)
                if ($previousStep) {
                    if (! $this->hookManager->runTransitionHooks($ctx)) {
                        throw new Exception("Bypass blocked by onTransition hook: '" . $previousStep->key . "' -> '" . $step->key . "'");
                    }
                }

                // Create execution record
                $stepExecutionModel = dynaflowStepExecutionModel();
                $execution = $stepExecutionModel::create([
                    'dynaflow_instance_id' => $instance->id,
                    'dynaflow_step_id'     => $step->id,
                    'executed_by_type'     => $user->getMorphClass(),
                    'executed_by_id'       => $user->getKey(),
                    'decision'             => DynaflowStatus::AUTO_APPROVED->value,
                    'note'                 => 'Auto-approved via bypass (custom_steps)',
                    'bypassed'             => true,
                    'duration'             => 0,
                    'execution_started_at' => now(),
                    'executed_at'          => now(),
                ]);

                $ctx->execution = $execution;

                // Run afterTransitionTo hooks
                $this->hookManager->runAfterTransitionToHooks($ctx);

                $previousStep  = $step;
                $lastExecution = $execution;
            }

            // Get final step for completion
            $finalStep = $lastStep;
            $ctx       = new DynaflowContext(
                instance: $instance,
                targetStep: $finalStep,
                decision: DynaflowStatus::AUTO_APPROVED->value,
                user: $user,
                sourceStep: null,
                execution: $lastExecution,
                notes: 'Auto-approved via bypass (custom_steps)',
                data: [],
                isBypassed: true
            );

            $this->completeWorkflow($instance, $ctx);

            return $instance;
        });
    }

    /**
     * Build linear path from first to final step
     *
     * @return DynaflowStep[]
     */
    protected function buildLinearPath(DynaflowStep $firstStep): array
    {
        $path        = [];
        $currentStep = $firstStep;

        while ($currentStep) {
            $path[] = $currentStep;

            if ($currentStep->is_final) {
                break;
            }

            // Get next step (only one allowed in linear workflow)
            $currentStep = $currentStep->allowedTransitions()->first();
        }

        return $path;
    }

    /**
     * Transition to target step
     * Automatically completes workflow if target step is final
     *
     * Pass `authorize: false` only for system actions (e.g. step timeouts)
     * where $user is recorded as the actor but is not an assignee.
     *
     * @throws \Exception
     * @throws \Throwable
     */
    public function transitionTo(
        DynaflowInstance $instance,
        DynaflowStep $targetStep,
        mixed $user,
        string $decision,
        ?string $notes = null,
        array $context = [],
        bool $authorize = true,
    ): DynaflowContext {
        if (! $instance->isPending()) {
            throw new Exception('Dynaflow instance is not pending');
        }

        $sourceStep = $instance->currentStep;

        $this->logger->debug('Transition requested', [
            'instance_id' => $instance->id,
            'from'        => $sourceStep?->key,
            'to'          => $targetStep->key,
            'decision'    => $decision,
            'user_id'     => $user->getKey(),
        ]);

        if ($authorize && ! $this->validator->canUserExecuteStep($sourceStep, $user, $instance)) {
            $this->logger->debug('Authorization failed', ['step_key' => $sourceStep?->key, 'user_id' => $user->getKey()]);
            throw new Exception('User not authorized to execute this step');
        }

        if (! $sourceStep->canTransitionTo($targetStep)) {
            $this->logger->debug('Invalid transition', ['from' => $sourceStep->key, 'to' => $targetStep->key]);
            throw new Exception('Invalid step transition (' . $sourceStep->key . ' -> ' . $targetStep->key . ')');
        }

        // Create context object
        $ctx = new DynaflowContext(
            instance: $instance,
            targetStep: $targetStep,
            decision: $decision,
            user: $user,
            sourceStep: $sourceStep,
            execution: null,
            notes: $notes,
            data: $context
        );

        // Run beforeTransitionTo hooks (can block)
        if (! $this->hookManager->runBeforeTransitionToHooks($ctx)) {
            $this->logger->debug('Transition blocked by beforeTransitionTo hook', ['step_key' => $targetStep->key]);
            throw new Exception('Step execution blocked by hook');
        }

        // Run transition hooks (can block)
        if (! $this->hookManager->runTransitionHooks($ctx)) {
            $this->logger->debug('Transition blocked by onTransition hook', ['from' => $sourceStep->key, 'to' => $targetStep->key]);
            throw new Exception('Transition blocked by hook');
        }

        return DB::transaction(function () use ($instance, $targetStep, $ctx) {
            $this->lockPendingInstance($instance);

            // Calculate duration
            $durationSeconds = $this->calculateDuration($instance, $ctx->sourceStep);

            // Create execution record
            $stepExecutionModel = dynaflowStepExecutionModel();
            $execution = $stepExecutionModel::create([
                'dynaflow_instance_id' => $instance->id,
                'dynaflow_step_id'     => $ctx->sourceStep->id,
                'executed_by_type'     => $ctx->user->getMorphClass(),
                'executed_by_id'       => $ctx->user->getKey(),
                'decision'             => $ctx->decision,
                'note'                 => $ctx->notes,
                'duration'             => (int) ($durationSeconds / 60), // Convert to minutes for storage
                'execution_started_at' => $instance->step_started_at,
                'executed_at'          => now(),
            ]);

            // Update context with execution
            $ctx->execution = $execution;

            $this->logger->debug('Execution recorded', [
                'execution_id' => $execution->id,
                'instance_id'  => $instance->id,
                'step_key'     => $ctx->sourceStep->key,
                'decision'     => $ctx->decision,
            ]);

            // Send notifications if enabled
            $this->sendStepNotifications($ctx);

            // completion_policy gate: a stateful step configured for 'all' or
            // 'quorum:N' holds at the source step until enough assignees have
            // acted. The execution row above already recorded this actor's
            // decision; only the advance is withheld.
            if (! $this->stepCompletionSatisfied($ctx->sourceStep, $instance)) {
                return $ctx;
            }

            // Update instance state
            $instance->update([
                'current_step_id' => $targetStep->id,
                'step_started_at' => now(),
            ]);

            // final steps get no row; completeWorkflow() ends the instance
            $instance->closeOpenStepInstance();
            if (! $targetStep->is_final) {
                $instance->openStepInstance($targetStep, $instance->step_started_at);
            }

            // Check if workflow should end
            if ($targetStep->is_final) {
                $this->completeWorkflow($instance, $ctx);
            } else {
                // Fire afterTransitionTo hook
                $this->hookManager->runAfterTransitionToHooks($ctx);

                // Reload instance before activating next step
                $instance = $instance->fresh();

                $this->logger->debug('Step activated', ['instance_id' => $instance->id, 'step_key' => $targetStep->key]);
                $this->activateStep($instance, $targetStep, $ctx->user, $ctx->decision);
            }

            event(new StepTransitioned($ctx));

            return $ctx;
        });
    }

    /**
     * Whether the recorded decisions already satisfy the step's completion_policy.
     */
    public function isStepCompletionSatisfied(DynaflowStep $step, DynaflowInstance $instance): bool
    {
        return $this->stepCompletionSatisfied($step, $instance);
    }

    /**
     * Whether a stateful step's completion_policy is satisfied and the
     * instance may advance past it. 'any' (default) is satisfied by the
     * first recorded approval; 'all' requires every assignee; 'quorum:N'
     * requires N.
     */
    protected function stepCompletionSatisfied(DynaflowStep $sourceStep, DynaflowInstance $instance): bool
    {
        $policy = $sourceStep->completion_policy ?? 'any';

        if ($policy === 'any') {
            return true;
        }

        $required = match (true) {
            $policy === 'all' => $sourceStep->assignees()->count(),
            str_starts_with($policy, 'quorum:') => (int) substr($policy, 7),
            default => 1,
        };

        $stepExecutionModel = dynaflowStepExecutionModel();
        $approvals = $stepExecutionModel::where('dynaflow_instance_id', $instance->id)
            ->where('dynaflow_step_id', $sourceStep->id)
            ->whereIn('decision', ['approved', 'auto_approved'])
            ->count();

        return $approvals >= $required;
    }

    /**
     * Cancel workflow explicitly
     * Can be called from any step
     *
     * @throws \Exception|\Throwable
     */
    public function cancelWorkflow(
        DynaflowInstance $instance,
        mixed $user,
        string $decision,
        ?string $notes = null,
        array $context = []
    ): DynaflowContext {
        if (! $instance->isPending()) {
            throw new Exception('Dynaflow instance is not pending');
        }

        $this->logger->debug('Cancellation requested', [
            'instance_id' => $instance->id,
            'decision'    => $decision,
            'user_id'     => $user->getKey(),
        ]);

        $sourceStep = $instance->currentStep;

        // Create context
        $ctx = new DynaflowContext(
            instance: $instance,
            targetStep: $sourceStep, // No target, staying at current
            decision: $decision,
            user: $user,
            sourceStep: $sourceStep,
            notes: $notes,
            data: $context
        );

        return DB::transaction(function () use ($instance, $ctx, $context) {
            $this->lockPendingInstance($instance);

            // Calculate duration
            $durationSeconds = $this->calculateDuration($instance, $ctx->sourceStep);

            // Create execution record for audit (only if there's a source step)
            if ($ctx->sourceStep) {
                $stepExecutionModel = dynaflowStepExecutionModel();
                $execution = $stepExecutionModel::create([
                    'dynaflow_instance_id' => $instance->id,
                    'dynaflow_step_id'     => $ctx->sourceStep->id,
                    'executed_by_type'     => $ctx->user->getMorphClass(),
                    'executed_by_id'       => $ctx->user->getKey(),
                    'decision'             => $ctx->decision,
                    'note'                 => $ctx->notes,
                    'duration'             => (int) ($durationSeconds / 60),
                    'execution_started_at' => $instance->step_started_at,
                    'executed_at'          => now(),
                ]);

                $ctx->execution = $execution;
            }

            // Update instance
            $status = $context['status'] ?? $ctx->decision;
            $instance->update([
                'status'       => $status,
                'cancelled_at' => now(),
            ]);

            $instance->closeOpenStepInstance($instance->cancelled_at);

            // Fire cancellation hooks
            $this->hookManager->runCancelHooks($ctx);

            event(new DynaflowCancelled($ctx));

            return $ctx;
        });
    }

    /**
     * Lock the instance row and re-check it against the in-memory copy, so two
     * requests acting at once (double click, two approvers) cannot both move it
     * or run the completion/cancel hooks twice. Must run inside a transaction.
     *
     * @throws \Exception
     */
    protected function lockPendingInstance(DynaflowInstance $instance): void
    {
        $locked = $instance->newQuery()->whereKey($instance->getKey())->lockForUpdate()->firstOrFail();

        if (! $locked->isPending()) {
            throw new Exception('Dynaflow instance is not pending');
        }

        if ($locked->current_step_id != $instance->current_step_id) {
            throw new Exception('Dynaflow instance has moved to another step');
        }
    }

    /**
     * Complete workflow normally (via final step)
     */
    protected function completeWorkflow(
        DynaflowInstance $instance,
        DynaflowContext $ctx
    ): void {
        // Status priority: step config > decision
        $status = $ctx->targetStep->workflow_status ?? $ctx->decision;

        $this->logger->debug('Workflow completed', ['instance_id' => $instance->id, 'status' => $status]);

        $instance->update([
            'status'       => $status,
            'completed_at' => now(),
        ]);

        $instance->closeOpenStepInstance($instance->completed_at);

        // Mark data as applied (before hooks so hooks can check this)
        $instance->dynaflowData?->update(['applied' => true]);

        // Fire completion hooks with FULL context
        $this->hookManager->runCompleteHooks($ctx);

        event(new DynaflowCompleted($ctx));
    }

    /**
     * Calculate duration in seconds since last execution or instance creation
     */
    protected function calculateDuration(
        DynaflowInstance $instance,
        ?DynaflowStep $currentStep
    ): int {
        $lastExecution = $instance->executions()
            ->where('dynaflow_step_id', $currentStep?->id)
            ->latest('executed_at')
            ->first();

        $startTime = $lastExecution?->executed_at ?? $instance->step_started_at ?? $instance->created_at;

        return now()->diffInSeconds($startTime, true);
    }

    /**
     * Check if workflow should be triggered based on field filtering rules.
     */
    protected function shouldTriggerBasedOnFields(Dynaflow $workflow, Model $model, array $data): bool
    {
        // Get original data from model
        $originalData = $model->only(array_keys($data));

        return $workflow->shouldTriggerForFields($originalData, $data);
    }

    /**
     * Automatically skip an inactive step and advance to the next one.
     * Creates a bypassed execution record for audit trail.
     * Throws if the inactive step has zero or multiple outgoing transitions (ambiguous).
     *
     * @throws Exception
     */
    protected function skipInactiveStep(
        DynaflowInstance $instance,
        DynaflowStep $skippedStep,
        mixed $user,
        string $decision = 'auto_advance'
    ): void {
        $transitions = $skippedStep->allowedTransitions()->get();

        if ($transitions->isEmpty()) {
            throw new Exception("Cannot skip inactive step '" . $skippedStep->key . "': it has no outgoing transitions");
        }

        if ($transitions->count() > 1) {
            throw new Exception("Cannot skip inactive step '" . $skippedStep->key . "': multiple outgoing transitions are ambiguous — ensure inactive steps have exactly one transition");
        }

        $nextStep = $transitions->first();

        $this->logger->debug('Skipping inactive step', [
            'instance_id' => $instance->id,
            'from_key'    => $skippedStep->key,
            'to_key'      => $nextStep->key,
        ]);

        $stepExecutionModel = dynaflowStepExecutionModel();
        $stepExecutionModel::create([
            'dynaflow_instance_id' => $instance->id,
            'dynaflow_step_id'     => $skippedStep->id,
            'executed_by_type'     => $user->getMorphClass(),
            'executed_by_id'       => $user->getKey(),
            'decision'             => 'skipped',
            'note'                 => 'Step automatically skipped (inactive)',
            'bypassed'             => true,
            'duration'             => 0,
            'execution_started_at' => now(),
            'executed_at'          => now(),
        ]);

        $instance->update([
            'current_step_id' => $nextStep->id,
            'step_started_at' => now(),
        ]);

        $instance->closeOpenStepInstance();
        if (! $nextStep->is_final) {
            $instance->openStepInstance($nextStep, $instance->step_started_at);
        }

        // Reload before activating to clear any stale relationship cache.
        $instance = $instance->fresh();

        $this->logger->debug('Step activated', ['instance_id' => $instance->id, 'step_key' => $nextStep->key]);
        $this->activateStep($instance, $nextStep, $user, $decision, $skippedStep);
    }

    /**
     * Activate a step: run onStepActivated hooks, then continue execution if
     * hooks did not already advance the instance.
     *
     * Re-entrancy guard: if the same (instance, step) pair is already being
     * activated higher in the call stack (e.g. a hook called transitionTo()
     * which routed back here), skip hooks to prevent infinite loops.
     *
     * @param  DynaflowStep|null  $sourceStep  Only needed when called from skipInactiveStep,
     *                                         so that completeWorkflow() has the correct sourceStep
     *                                         in its context.
     *
     * @throws \Exception
     */
    protected function activateStep(
        DynaflowInstance $instance,
        DynaflowStep $step,
        mixed $user,
        string $decision = 'auto_advance',
        ?DynaflowStep $sourceStep = null
    ): void {
        $activationKey = $instance->id . ':' . $step->id;

        if (isset($this->activatingSteps[$activationKey])) {
            throw new StepActivationLoopException((string) $instance->id, $step->key);
        }

        $this->activatingSteps[$activationKey] = true;

        try {
            $this->hookManager->runStepActivatedHooks($instance, $step, $user);

            $instance = $instance->fresh();

            if ($instance->current_step_id === $step->id) {
                if ($step->is_final && $sourceStep !== null) {
                    // Only reached when skipping an inactive step that leads directly to a final step.
                    // trigger() and transitionTo() handle final steps before calling activateStep().
                    $ctx = new DynaflowContext(
                        instance: $instance,
                        targetStep: $step,
                        decision: $decision,
                        user: $user,
                        sourceStep: $sourceStep,
                        execution: null,
                        notes: null,
                        data: [],
                        isBypassed: false
                    );
                    $this->completeWorkflow($instance, $ctx);
                } elseif ($step->isSkippable()) {
                    $this->skipInactiveStep($instance, $step, $user, $decision);
                } elseif ($step->isAutoExecutable()) {
                    $this->autoStepExecutor->execute($instance, $step, $user);
                } elseif (! $step->is_final && ! $this->validator->hasAssignees($step, $instance)) {
                    // nobody can act yet; the instance waits here until someone is assigned
                    event(new StepAwaitingAssignee($instance, $step));
                }
            } else {
                $this->logger->debug('Step activation hook advanced instance — skipping engine continuation', [
                    'instance_id'         => $instance->id,
                    'step_key'            => $step->key,
                    'advanced_to_step_id' => $instance->current_step_id,
                ]);
            }
        } finally {
            unset($this->activatingSteps[$activationKey]);
        }
    }

    /**
     * Resolve which Dynaflow to run for the given topic/action.
     * First checks registered resolver callbacks, then falls back to the DB query.
     */
    protected function resolveWorkflow(string $topic, string $action, ?Model $model, array $data, mixed $user): ?Dynaflow
    {
        $resolved = $this->hookManager->resolveWorkflow($topic, $action, $model, $data, $user);

        if ($resolved !== null) {
            return $resolved;
        }

        // A registered resolver's null is authoritative when the app opted out
        // of the fallback — otherwise a broad definition (e.g. no matcher_conditions)
        // would catch documents a stricter resolver deliberately routed around.
        if ($this->hookManager->resolveFallbackDisabled() && $this->hookManager->hasResolverFor($topic, $action)) {
            return null;
        }

        return Dynaflow::where('topic', $topic)
            ->where('action', $action)
            ->where('active', true)
            ->first();
    }

    /**
     * Apply changes directly without workflow (no workflow configured or user has exception).
     * Executes completion hooks to perform the actual action.
     *
     * @return mixed The result from the completion hook (usually the model)
     */
    protected function applyDirectly(string $topic, string $action, ?Model $model, array $data, mixed $user, array $metadata = []): mixed
    {
        $this->logger->debug('Applying directly', ['topic' => $topic, 'action' => $action]);

        $instanceModel = dynaflowInstanceModel();
        $dataModel     = dynaflowDataModel();

        // Create a temporary instance for the hook to access data
        $tempInstance = new $instanceModel([
            'dynaflow_id' => null,
            'model_type'  => $model?->getMorphClass(),
            'model_id'    => $model?->getKey(),
            'status'      => DynaflowStatus::COMPLETED->value,
            'metadata'    => $metadata,
        ]);

        // Attach a temporary dynaflowData relation
        $tempData = new $dataModel(['data' => $data]);
        $tempInstance->setRelation('dynaflowData', $tempData);
        $tempInstance->setRelation('model', $model);

        // Store topic and action temporarily
        $tempWorkflow = new Dynaflow(['topic' => $topic, 'action' => $action]);
        $tempInstance->setRelation('dynaflow', $tempWorkflow);

        // Create a temporary final step for context
        $tempStep = new DynaflowStep([
            'name'            => 'Direct Application',
            'is_final'        => true,
            'workflow_status' => DynaflowStatus::COMPLETED->value,
        ]);

        // Create context for direct application
        $ctx = new DynaflowContext(
            instance: $tempInstance,
            targetStep: $tempStep,
            decision: DynaflowStatus::APPROVED->value, // Direct application is considered approved
            user: $user,
            sourceStep: null,
            execution: null,
            notes: 'Direct application - no workflow',
            data: []
        );

        // Run completion hooks - they will perform the actual action
        $this->hookManager->runCompleteHooks($ctx);

        // Return the model (or result from hook)
        return $tempInstance->model ?? $model;
    }

    /**
     * Advance past $sourceStep without recording a new execution, because
     * decisions carried forward by a cross-version instance migration already
     * satisfy it. Authorization and the execution record are skipped; the
     * caller is responsible for having checked the carried decisions.
     *
     * Only a stateful target is allowed. A final target would complete the
     * workflow, and a stateless one could auto-chain into completion, both as
     * a side effect of a migration rather than a human decision.
     *
     * @throws Exception when the instance is not pending or not on $sourceStep,
     *                   or $targetStep is final, auto-executable, or not a
     *                   valid transition from $sourceStep.
     */
    public function advancePastCarriedStep(
        DynaflowInstance $instance,
        DynaflowStep $sourceStep,
        DynaflowStep $targetStep,
        mixed $attributedTo,
        ?string $notes = null,
    ): DynaflowContext {
        if (! $instance->isPending()) {
            throw new Exception('Dynaflow instance is not pending');
        }

        if ((int) $instance->current_step_id !== (int) $sourceStep->id) {
            throw new Exception('Dynaflow instance is not on step (' . $sourceStep->key . ')');
        }

        if ($targetStep->is_final) {
            throw new Exception('advancePastCarriedStep() refuses to advance into a final step (' . $targetStep->key . ')');
        }

        if ($targetStep->isAutoExecutable()) {
            throw new Exception('advancePastCarriedStep() refuses to advance into an auto-executable step (' . $targetStep->key . ')');
        }

        if (! $sourceStep->canTransitionTo($targetStep)) {
            throw new Exception('Invalid step transition (' . $sourceStep->key . ' -> ' . $targetStep->key . ')');
        }

        $ctx = new DynaflowContext(
            instance: $instance,
            targetStep: $targetStep,
            decision: DynaflowStepExecution::DECISION_MIGRATED,
            user: $attributedTo,
            sourceStep: $sourceStep,
            execution: null,
            notes: $notes,
            data: [],
        );

        return DB::transaction(function () use ($instance, $targetStep, $ctx) {
            $instance->closeOpenStepInstance();

            $instance->update([
                'current_step_id' => $targetStep->id,
                'step_started_at' => now(),
            ]);

            $instance->openStepInstance($targetStep, $instance->step_started_at);

            $this->hookManager->runAfterTransitionToHooks($ctx);

            $instance = $instance->fresh();

            $this->logger->debug('Step activated (carried completion)', [
                'instance_id' => $instance->id,
                'step_key'    => $targetStep->key,
            ]);
            $this->activateStep($instance, $targetStep, $ctx->user, $ctx->decision);

            event(new StepTransitioned($ctx));

            return $ctx;
        });
    }

    /**
     * Send step notifications based on metadata settings
     */
    protected function sendStepNotifications(DynaflowContext $ctx): void
    {
        $sourceStep = $ctx->sourceStep;

        if (! $sourceStep) {
            return;
        }

        // Determine which notification setting to check based on decision
        $notificationKey = match (strtolower($ctx->decision)) {
            'approved', 'approve' => 'notify_on_approve',
            'rejected', 'reject' => 'notify_on_reject',
            'request_edit', 'edit' => 'notify_on_edit_request',
            default => null,
        };

        // Check if notifications are enabled for this decision type
        if ($notificationKey && $sourceStep->getMetadata($notificationKey)) {
            // Get assignees for the source step
            $assignees = $sourceStep->assignees()
                ->with('assignable')
                ->get()
                ->pluck('assignable')
                ->filter();

            if ($assignees->isNotEmpty()) {
                DB::afterCommit(function () use ($assignees, $ctx) {
                    Notification::send($assignees, new DynaflowStepNotification($ctx));
                });
            }
        }
    }
}
