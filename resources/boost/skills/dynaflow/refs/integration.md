# Integration & Workflow Execution Reference

## Controller Setup

```php
use RSE\DynaFlow\Traits\UsesDynaflow;

class PostController extends Controller
{
    use UsesDynaflow;

    public function update(Request $request, Post $post)
    {
        $validated = $request->validate([...]);
        
        $result = $this->processDynaflow(
            topic: Post::class,
            action: 'update',
            model: $post,
            data: $validated
        );

        return $this->dynaflowResponse($result);
    }
}
```

## Creating Workflows

```php
use RSE\DynaFlow\Models\Dynaflow;
use RSE\DynaFlow\Models\DynaflowStep;

$workflow = Dynaflow::create([
    'name' => ['en' => 'Post Approval'],
    'topic' => Post::class,
    'action' => 'update',
    'active' => true,
]);

$step1 = DynaflowStep::create([
    'dynaflow_id' => $workflow->id,
    'key' => 'manager_review',
    'name' => ['en' => 'Manager Review'],
    'order' => 1,
]);

$step2 = DynaflowStep::create([
    'dynaflow_id' => $workflow->id,
    'key' => 'final_approval',
    'name' => ['en' => 'Final Approval'],
    'order' => 2,
    'is_final' => true,
]);

$step1->allowedTransitions()->attach($step2->id);
```

## End-State Steps

Multiple outcomes with explicit statuses:

```php
$approvedStep = DynaflowStep::create([
    'key' => 'approved',
    'is_final' => true,
    'workflow_status' => 'approved',
]);

$rejectedStep = DynaflowStep::create([
    'key' => 'rejected',
    'is_final' => true,
    'workflow_status' => 'rejected',
]);
```

## Assigning Users

```php
use RSE\DynaFlow\Models\DynaflowStepAssignee;

// Specific user
DynaflowStepAssignee::create([
    'dynaflow_step_id' => $step->id,
    'assignable_type' => (new User)->getMorphClass(),
    'assignable_id' => $userId,
]);

// Role/group
DynaflowStepAssignee::create([
    'dynaflow_step_id' => $step->id,
    'assignable_type' => (new Role)->getMorphClass(),
    'assignable_id' => $roleId,
]);
```

## Executing Transitions

```php
use RSE\DynaFlow\Services\DynaflowEngine;

$engine = app(DynaflowEngine::class);

// Approve and move to next step
$engine->transitionTo(
    instance: $instance,
    targetStep: $nextStep,
    user: auth()->user(),
    decision: 'approved',
    notes: 'Looks good',
    context: []
);

// Reject/cancel
$engine->cancelWorkflow(
    instance: $instance,
    user: auth()->user(),
    decision: 'rejected',
    notes: $request->reason
);
```

## Decision Values

Decision is freeform string - use any value:
- `'approved'`
- `'rejected'`
- `'escalated'`
- `'conditional_approval'`
- `'request_edit'`

## Workflow Lifecycle

What the engine writes at each stage (for reading and querying; don't create these rows yourself):

### 1. Triggered
```php
$instance = DynaflowInstance::create([
    'dynaflow_id' => $workflow->id,
    'model_type' => $post->getMorphClass(),
    'model_id' => $post->getKey(),
    'status' => DynaflowStatus::PENDING->value,
    'triggered_by_type' => $user->getMorphClass(),
    'triggered_by_id' => $user->getKey(),
    'current_step_id' => $firstStep->id,
    'step_started_at' => now(),
]);

DynaflowData::create([
    'dynaflow_instance_id' => $instance->id,
    'data' => $data,
    'applied' => false,
]);
```

### 2. Step Transition (`transitionTo`)
```php
// Execution record for the step that was acted on
DynaflowStepExecution::create([
    'dynaflow_instance_id' => $instance->id,
    'dynaflow_step_id' => $sourceStep->id,
    'executed_by_type' => $user->getMorphClass(),
    'executed_by_id' => $user->getKey(),
    'decision' => $decision,
    'note' => $notes,
    'duration' => $minutes, // stored in minutes
    'execution_started_at' => $instance->step_started_at,
    'executed_at' => now(),
]);

// Instance moves to the target step
$instance->update([
    'current_step_id' => $targetStep->id,
    'step_started_at' => now(),
]);
```

### 3. Final Step
```php
// Status comes from the final step's workflow_status (e.g. approved, rejected)
$instance->update([
    'status' => $targetStep->workflow_status,
    'completed_at' => now(),
]);
$instance->dynaflowData?->update(['applied' => true]);

// whenCompleted hooks run; your hook applies the data, e.g.:
$post->update($instance->dynaflowData->data);
```

### 4. Cancelled (`cancelWorkflow`)
```php
// Status comes from $context['status'], else the decision string
$instance->update([
    'status' => $context['status'] ?? $decision,
    'cancelled_at' => now(),
]);

// whenCancelled hooks run
```

## Finding Next Steps

```php
if ($instance->currentStep) {
    $nextSteps = $instance->currentStep->allowedTransitions;
} else {
    // First step
    $nextSteps = $instance->dynaflow->steps()->orderBy('order')->limit(1)->get();
}
```

## Step Authorization

**Scoped authorization**:
```php
// Specific workflow
Dynaflow::builder()
    ->forWorkflow(Post::class, 'update')
    ->authorizeStepUsing()
    ->execute(function ($step, $user, $instance) {
        if ($step->key === 'manager_review') {
            return $user->isManagerOf($instance->model);
        }
        return null;
    });

// All workflows (global) - or use authorizeStepUsing() shortcut
Dynaflow::builder()
    ->authorizeStepUsing()
    ->execute(function ($step, $user, $instance) {
        if ($user->hasRole('admin')) return true;
        return null;
    });
```

## Complete Controller Example

```php
class WorkflowController extends Controller
{
    public function __construct(private DynaflowEngine $engine) {}

    public function show(DynaflowInstance $instance)
    {
        $instance->load(['dynaflow', 'currentStep', 'executions.executedBy']);
        
        $nextSteps = $instance->currentStep
            ? $instance->currentStep->allowedTransitions
            : $instance->dynaflow->steps()->orderBy('order')->limit(1)->get();

        return view('app.workflows.show', compact('instance', 'nextSteps'));
    }

    public function approve(DynaflowInstance $instance, Request $request)
    {
        $validated = $request->validate([
            'next_step_key' => 'required|string',
            'note' => 'nullable|string',
        ]);

        $nextStep = DynaflowStep::where('key', $validated['next_step_key'])
            ->where('dynaflow_id', $instance->dynaflow_id)
            ->firstOrFail();

        $this->engine->transitionTo(
            instance: $instance,
            targetStep: $nextStep,
            user: auth()->user(),
            decision: 'approved',
            notes: $validated['note'] ?? null
        );

        return redirect()->route('workflows.index')
            ->with('success', 'Step approved');
    }

    public function reject(DynaflowInstance $instance, Request $request)
    {
        $validated = $request->validate(['reason' => 'required']);

        $this->engine->cancelWorkflow(
            instance: $instance,
            user: auth()->user(),
            decision: 'rejected',
            notes: $validated['reason']
        );

        return redirect()->route('workflows.index')
            ->with('success', 'Workflow rejected');
    }
}
```

## Step Transitions

**Linear**:
```php
$step1->allowedTransitions()->attach($step2->id);
$step2->allowedTransitions()->attach($step3->id);
```

**Branching**:
```php
$step1->allowedTransitions()->attach([$step2->id, $step3->id]);
$step2->allowedTransitions()->attach($step4->id);
$step3->allowedTransitions()->attach($step4->id);
```

**Conditional**:
```php
Dynaflow::builder()
    ->transition()
    ->from('manager_review')
    ->to('final_approval')
    ->execute(function ($ctx) {
        if ($ctx->instance->model->amount > 10000) return true;
        return false;
    });
```

## Bypass Exceptions

```php
use RSE\DynaFlow\Models\DynaflowException;

// Permanent
DynaflowException::create([
    'dynaflow_id' => $workflow->id,
    'exceptionable_type' => User::class,
    'exceptionable_id' => $adminUser->id,
]);

// Time-limited
DynaflowException::create([
    'dynaflow_id' => $workflow->id,
    'exceptionable_type' => User::class,
    'exceptionable_id' => $userId,
    'starts_at' => now(),
    'ends_at' => now()->addDays(7),
]);

// Scoped exception (specific workflow)
Dynaflow::builder()
    ->forWorkflow(Post::class, 'update')
    ->resolveExceptionUsing()
    ->execute(function ($workflow, $user) {
        return $user->isOwnerOf($workflow->model);
    });

// Global exception (all workflows) - or use resolveExceptionUsing() shortcut
Dynaflow::builder()
    ->resolveExceptionUsing()
    ->execute(function ($workflow, $user) {
        return $user->hasRole('super_admin');
    });
```
