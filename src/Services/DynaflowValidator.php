<?php

namespace RSE\DynaFlow\Services;

use Illuminate\Database\Eloquent\Model;
use RSE\DynaFlow\DynaflowHookManager;
use RSE\DynaFlow\Enums\DynaflowStatus;
use RSE\DynaFlow\Models\Dynaflow;
use RSE\DynaFlow\Models\DynaflowInstance;
use RSE\DynaFlow\Models\DynaflowStep;

class DynaflowValidator
{
    public function __construct(
        protected DynaflowHookManager $hookManager
    ) {}

    public function shouldBypassDynaflow(Dynaflow $workflow, $user): bool
    {
        if ($this->hookManager->hasExceptionResolver()) {
            $customResult = $this->hookManager->resolveException($workflow, $user);

            if ($customResult !== null) {
                return $customResult;
            }
        }

        $exceptions = $workflow->exceptions()
            ->where('exceptionable_type', $user->getMorphClass())
            ->where('exceptionable_id', $user->getKey())
            ->get();

        foreach ($exceptions as $exception) {
            if ($exception->isActive()) {
                return true;
            }
        }

        return false;
    }

    public function getActiveDuplicateInstance(Dynaflow $workflow, Model $model): ?DynaflowInstance
    {
        $instanceModel = dynaflowInstanceModel();

        return $instanceModel::where('dynaflow_id', $workflow->id)
            ->where('model_type', $model->getMorphClass())
            ->where('model_id', $model->getKey())
            ->where('status', DynaflowStatus::PENDING->value)
            ->first();
    }

    public function canUserExecuteStep(DynaflowStep $step, $user, ?DynaflowInstance $instance = null): bool
    {
        $workflow    = $step->dynaflow;
        $workflowKey = $workflow->topic . '::' . $workflow->action;

        // 1. Check per-workflow authorizer (highest priority)
        if ($instance && $this->hookManager->hasWorkflowAuthorizer($workflowKey)) {
            $result = $this->hookManager->resolveWorkflowAuthorization($workflowKey, $step, $user, $instance);
            if ($result !== null) {
                return $result;
            }
        }

        // 2. Check global custom resolver
        if ($this->hookManager->hasAuthorizationResolver()) {
            $customResult = $this->hookManager->resolveAuthorization($step, $user, $instance);

            if ($customResult !== null) {
                return $customResult;
            }
        }

        // 3. Assignees, resolved live on every check so a changed approver
        // takes effect immediately. Nobody assigned means nobody may act: the
        // instance stays pending on this step until someone is.
        $resolved = $this->hookManager->hasAssigneeResolver()
            ? $this->hookManager->findAssignees($step, $user, $instance)
            : null;

        if ($resolved !== null) {
            return collect($resolved)->contains(fn ($assignee) => $this->isSameUser($assignee, $user));
        }

        // 4. Stored assignees. With an $instance, only rows for that instance
        // plus static rows (NULL instance id) count, so an approver resolved
        // for one instance is never authorized on another.
        $query = $step->assignees()
            ->where('assignable_type', $user->getMorphClass())
            ->where('assignable_id', $user->getKey());

        if ($instance !== null) {
            $query->forInstance($instance->getKey());
        }

        return $query->exists();
    }

    /**
     * Whether anyone is currently assigned to the step, resolved the same way
     * as canUserExecuteStep() (resolvers get a null `$user` here).
     */
    public function hasAssignees(DynaflowStep $step, ?DynaflowInstance $instance = null): bool
    {
        $resolved = $this->hookManager->hasAssigneeResolver()
            ? $this->hookManager->findAssignees($step, null, $instance)
            : null;

        if ($resolved !== null) {
            return $resolved !== [];
        }

        $query = $step->assignees();

        if ($instance !== null) {
            $query->forInstance($instance->getKey());
        }

        return $query->exists();
    }

    /**
     * Resolver results may be models or plain ids of the acting user's type.
     */
    protected function isSameUser(mixed $assignee, $user): bool
    {
        if ($assignee instanceof Model) {
            return $assignee->getMorphClass() === $user->getMorphClass()
                && (string) $assignee->getKey() === (string) $user->getKey();
        }

        return is_scalar($assignee) && (string) $assignee === (string) $user->getKey();
    }
}
