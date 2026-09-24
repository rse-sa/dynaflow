# Hook System Reference

## Flexible Callback Parameters

**All hooks support flexible dependency injection:**

**Resolution Priority:** Type hint → Parameter name → Positional → Default → Nullable → Exception

**Examples:**
```php
// Type hint - any order
Dynaflow::builder()
    ->forWorkflow(Post::class, 'update')
    ->whenCompleted()
    ->execute(function (Post $model, array $data) {
        $model->update($data);
    });

// Parameter name
Dynaflow::builder()
    ->forWorkflow(Post::class, 'update')
    ->beforeTriggering()
    ->execute(function ($data, $user) {});

// Only what you need
Dynaflow::builder()
    ->forWorkflow(Post::class, 'update')
    ->whenCompleted()
    ->execute(function (Post $post) {
        $post->publish();
    });

// Backward compatible
Dynaflow::builder()
    ->forWorkflow(Post::class, 'update')
    ->whenCompleted()
    ->execute(function ($ctx) {
        $ctx->model()->update($ctx->pendingData());
    });
```

**Available params by hook:**
- whenCompleted/whenCancelled/beforeTransitionTo/afterTransitionTo/transition: `ctx`, `context`, `instance`, `sourceStep`, `targetStep`, `step`, `decision`, `user`, `execution`, `notes`, `model`, `data`, `workflow`, `metadata`
- beforeTriggering / beforeStarting: `workflow`, `model`, `data`, `user`
- afterTriggering / whenStarted: `workflow`, `instance`, `model`, `user`
- whenStepActivated: `instance`, `step`, `workflow`, `user`, `model`
- authorizeStepUsing / resolveAssigneesUsing: `step`, `user`, `instance`, `workflow`, `model`
- resolveExceptionUsing: `workflow`, `user`

## Hook Types

### whenCompleted
Runs when workflow reaches any final step.

```php
Dynaflow::builder()
    ->forWorkflow($topic, $action)
    ->whenCompleted()
    ->execute(function (DynaflowContext $ctx) {
        $ctx->instance;     // DynaflowInstance
        $ctx->user;         // User who executed
        $ctx->decision;     // Freeform string
        $ctx->sourceStep;   // Previous step
        $ctx->targetStep;   // Final step reached
        $ctx->execution;    // Execution record
        $ctx->notes;        // Optional notes

        $ctx->model();           // Get model
        $ctx->pendingData();     // Get pending changes
        $ctx->workflowStatus();  // Get status
        $ctx->duration();        // Seconds
        $ctx->isBypassed();      // Check bypass
    });
```

### whenCancelled
Runs when workflow cancelled via `cancelWorkflow()` or rejected.

```php
Dynaflow::builder()
    ->forWorkflow($topic, $action)
    ->whenCancelled()
    ->execute(function (DynaflowContext $ctx) {
        $reason = $ctx->decision;  // 'rejected', 'cancelled', etc.
        $notes = $ctx->notes;
    });
```

### beforeTriggering
Runs before workflow triggered. Return `false` to skip.

```php
Dynaflow::builder()
    ->forWorkflow($topic, $action)
    ->beforeTriggering()
    ->execute(function ($workflow, $model, $data, $user) {
        if ($shouldSkip) return false;
        return true;
    });
```

### beforeTransitionTo / afterTransitionTo
Run before/after specific steps.

```php
Dynaflow::builder()
    ->beforeTransitionTo('manager_review')
    ->execute(function (DynaflowContext $ctx) {
        if ($ctx->user->on_leave) return false;
        return true;
    });

Dynaflow::builder()
    ->afterTransitionTo('manager_review')
    ->execute(function (DynaflowContext $ctx) {
        Log::info('Step executed', ['step' => $ctx->targetStep->name]);
    });
```

### transition()
Run when transitioning between steps. Can block.

```php
Dynaflow::builder()
    ->transition()
    ->from('manager_review')
    ->to('final_approval')
    ->execute(function (DynaflowContext $ctx) {
        if ($ctx->model()->amount > 10000) return true;
        return false;
    });

// Wildcards
Dynaflow::builder()
    ->transition()
    ->from('*')
    ->to('final_approval')
    ->execute(function (DynaflowContext $ctx) {});

Dynaflow::builder()
    ->transition()
    ->from('manager_review')
    ->to('*')
    ->execute(function (DynaflowContext $ctx) {});
```

### whenStepActivated
Run when step becomes current.

**Scoped:**
```php
// Specific workflow & step
Dynaflow::builder()
    ->forWorkflow(Post::class, 'update')
    ->whenStepActivated('manager_review')
    ->execute(function (Post $model, User $user) {
        Mail::to($user)->send(new ReviewRequired($model));
    });

// All steps in workflow
Dynaflow::builder()
    ->forWorkflow(Post::class, 'update')
    ->whenStepActivated('*')
    ->execute(function (Post $model, $step) {
        Log::info("Step {$step->key} activated for post {$model->id}");
    });
```

**Global:**
```php
// All workflows
Dynaflow::builder()
    ->whenStepActivated('*')
    ->execute(function ($instance, $step) {
        $instance->update(['step_started_at' => now()]);
    });
```

### resolveWorkflowUsing
Selects which `Dynaflow` to run. Return a `Dynaflow` instance to use it, or `null` to fall back to the default topic+action query.

```php
// Scoped
Dynaflow::forWorkflow(Asset::class, 'update')
    ->resolveWorkflowUsing()
    ->execute(function (Asset $model) {
        return $model->location_id === $locationAId
            ? Dynaflow::find(LOCATION_A_WORKFLOW_ID)
            : null;
    });

// Global (all workflows)
Dynaflow::builder()
    ->globally()
    ->resolveWorkflowUsing()
    ->execute(fn ($topic, $action, $model) => ...);
```

Available params: `$topic`, `$action`, `$model`, `$data`, `$user` (flexible DI).

## Wildcards

```php
// All actions for Post
Dynaflow::builder()
    ->forWorkflow(Post::class, '*')
    ->whenCompleted()
    ->execute(fn($ctx) => ...);

// All topics for create
Dynaflow::builder()
    ->forWorkflow('*', 'create')
    ->whenCompleted()
    ->execute(fn($ctx) => ...);

// All topics and actions
Dynaflow::builder()
    ->forWorkflow('*', '*')
    ->whenCompleted()
    ->execute(fn($ctx) => ...);
```

## Resolver Hooks

These return a value instead of reacting to an event. Scope them with `forWorkflow()` like other hooks.

```php
// Who may act on a step. Return true/false, or null to fall back to the step's assignees.
Dynaflow::builder()->authorizeStepUsing()
    ->execute(fn ($step, $user, $instance) => $user->hasRole('admin') ? true : null);

// Whether this user bypasses the workflow. Return true/false, or null for the default check.
Dynaflow::builder()->resolveExceptionUsing()
    ->execute(fn ($workflow, $user) => $user->is_super_admin ? true : null);

// Assignees for a step. Return an array of user IDs. Replaces the step's DB assignees.
Dynaflow::builder()->resolveAssigneesUsing()
    ->execute(fn ($step, $instance) => [$instance->model->department->manager_id]);
```

Authorization order: per-workflow `authorizeStepUsing` → global `authorizeStepUsing` → assignees (resolver result, resolved live on every check; else DB rows matched by type and id). An empty assignee list means nobody can act: the instance stays pending until someone is assigned. Resolvers may return ids, models or a collection.

## Hook Execution Order

Trigger: `beforeTriggering` (return false to abort) → instance created → `afterTriggering` → `whenStepActivated` for the first step.

Transition (`transitionTo`): `beforeTransitionTo` (return false to abort) → `transition` (return false to abort) → execution record written, instance moved → then:
- target step is final: `whenCompleted` (`afterTransitionTo` does not run)
- otherwise: `afterTransitionTo` → `whenStepActivated` for the target step

Cancel (`cancelWorkflow`): `whenCancelled`.

Within each type:
1. `*::*` (global)
2. `$topic::*` (topic wildcards)
3. `*::$action` (action wildcards)
4. `$topic::$action` (specific)

## Pattern A: End-State Steps

Multiple final steps for different outcomes:

```php
$approvedStep = DynaflowStep::create([
    'key' => 'approved',
    'is_final' => true,
    'workflow_status' => 'approved'
]);

$rejectedStep = DynaflowStep::create([
    'key' => 'rejected',
    'is_final' => true,
    'workflow_status' => 'rejected'
]);

// Hook
Dynaflow::builder()
    ->forWorkflow(Post::class, 'update')
    ->whenCompleted()
    ->execute(function (DynaflowContext $ctx) {
        if ($ctx->targetStep->key === 'approved') {
            $ctx->model()->update($ctx->pendingData());
        }
    });

// Or separate hooks
Dynaflow::builder()
    ->afterTransitionTo('approved')
    ->execute(fn($ctx) => $ctx->model()->update($ctx->pendingData()));

Dynaflow::builder()
    ->afterTransitionTo('rejected')
    ->execute(fn($ctx) => Mail::to($ctx->instance->triggeredBy)->send(...));
```

## Pattern B: Simple Cancellation

No rejected step, just cancel from controller:

```php
$engine->cancelWorkflow($instance, $user, 'rejected', $request->reason);

// Hook
Dynaflow::builder()
    ->forWorkflow(Post::class, 'update')
    ->whenCancelled()
    ->execute(function (DynaflowContext $ctx) {
        Mail::to($ctx->instance->triggeredBy)->send(new RequestRejected($ctx->notes));
    });
```

## Custom Context Data

```php
// In controller
$engine->transitionTo(
    instance: $instance,
    targetStep: $step,
    user: $user,
    decision: 'approved',
    notes: 'LGTM',
    context: ['ip_address' => $request->ip(), 'reason_code' => 'A1']
);

// In hook
Dynaflow::builder()
    ->forWorkflow(Post::class, 'create')
    ->whenCompleted()
    ->execute(function (DynaflowContext $ctx) {
        $ip = $ctx->get('ip_address');
        $code = $ctx->get('reason_code');
    });
```

## Conditional Logic by Decision

```php
Dynaflow::builder()
    ->forWorkflow(Post::class, 'update')
    ->whenCompleted()
    ->execute(function (DynaflowContext $ctx) {
        match($ctx->decision) {
            'approved' => $ctx->model()->update($ctx->pendingData()),
            'approved_with_conditions' => $ctx->model()->update([
                ...$ctx->pendingData(),
                'requires_review' => true
            ]),
            'escalated' => Mail::to($admin)->send(new EscalatedRequest($ctx)),
            default => null
        };
    });
```

## Access Previous Steps

```php
Dynaflow::builder()
    ->forWorkflow(Post::class, 'create')
    ->whenCompleted()
    ->execute(function (DynaflowContext $ctx) {
        $executions = $ctx->instance->executions;
        foreach ($executions as $execution) {
            Log::info('Step', [
                'step' => $execution->step->name,
                'decision' => $execution->decision,
                'by' => $execution->executedBy->name
            ]);
        }
    });
```
