# Hook System

Dynaflow hooks define what happens when workflows complete, are cancelled, or transition between steps.

## Flexible Callback Parameters

**All hooks support flexible dependency injection** - parameters resolved by type hint, name, or position.

### Resolution Priority

1. **Type hint** (instanceof check) - highest priority
2. **Parameter name** (key match)
3. **Positional** (numeric index - backwards compatibility)
4. **Default value**
5. **Nullable** (return null)
6. **Exception** (if unresolvable)

### Examples

```php
use RSE\DynaFlow\Facades\Dynaflow;

// Type hint matching - any order works
Dynaflow::builder()
    ->forWorkflow(Post::class, 'update')
    ->whenCompleted()
    ->execute(function (Post $model, array $data) {
        $model->update($data);
    });

// Parameter name matching (no type hint needed)
Dynaflow::builder()
    ->forWorkflow(Post::class, 'update')
    ->beforeStarting()
    ->execute(function ($data, $user) {
        // Resolved by parameter names
    });

// Mixed - type hint + parameter name
Dynaflow::builder()
    ->whenTransitioning()
    ->to('review')
    ->execute(function (User $user, $decision) {
        Log::info("{$user->name} decided: {$decision}");
    });

// Only use what you need (other params ignored)
Dynaflow::builder()
    ->forWorkflow(Post::class, 'update')
    ->whenCompleted()
    ->execute(function (Post $post) {
        $post->publish();
    });

// Backward compatible - positional still works
Dynaflow::builder()
    ->forWorkflow(Post::class, 'update')
    ->whenCompleted()
    ->execute(function ($ctx) {
        $ctx->model()->update($ctx->pendingData());
    });
```

### Available Parameters by Hook Type

| Hook Type | Available Parameters |
|-----------|---------------------|
| whenCompleted, whenCancelled, beforeTransitionTo, afterTransitionTo, transition | `ctx`, `context`, `instance`, `sourceStep`, `targetStep`, `step`, `decision`, `user`, `execution`, `notes`, `model`, `data`, `workflow`, `metadata` |
| beforeTriggering / beforeStarting | `workflow`, `model`, `data`, `user` |
| afterTriggering / whenStarted | `workflow`, `instance`, `model`, `user` |
| whenStepActivated | `instance`, `step`, `workflow`, `user`, `model` |

**Type hints always match first:**
```php
// Post model resolved by type, even if parameter name is different
Dynaflow::builder()
    ->forWorkflow(Post::class, 'update')
    ->whenCompleted()
    ->execute(function (Post $entity) {
        // $entity gets the Post model instance
    });
```

## Workflow Metadata

You can attach custom metadata to workflow instances when triggering them. This metadata is stored in the `metadata` JSON column and accessible in all hooks via `DynaflowContext`.

### Passing Metadata

```php
// In controller
$result = $this->processDynaflow(
    topic: Post::class,
    action: 'create',
    model: null,
    data: $validated,
    metadata: [
        'priority' => 'high',
        'source' => 'api',
        'reference_id' => $request->ref_id,
        'tags' => ['urgent', 'legal-review'],
    ]
);

// Or using DynaflowEngine directly
$engine->trigger(
    topic: Post::class,
    action: 'update',
    model: $post,
    data: $data,
    user: $user,
    metadata: ['custom_key' => 'custom_value']
);
```

### Accessing Metadata in Hooks

```php
// Pattern 1: Direct parameter injection (recommended for simple cases)
Dynaflow::forWorkflow(Post::class, 'create')
    ->whenCompleted()
    ->execute(function (array $metadata) {
        $priority = $metadata['priority'] ?? 'normal';
        $source = $metadata['source'] ?? 'unknown';

        if ($priority === 'high') {
            // Handle high priority workflows
        }
    });

// Pattern 2: Via DynaflowContext (recommended when you need other context data)
Dynaflow::forWorkflow(Post::class, 'create')
    ->whenCompleted()
    ->execute(function (DynaflowContext $ctx) {
        // Get specific metadata value
        $priority = $ctx->meta('priority');  // 'high'

        // Get all metadata as array
        $allMeta = $ctx->meta();
        // ['priority' => 'high', 'source' => 'api', ...]

        // Check if key exists (returns null if not found)
        if ($ctx->meta('urgent_flag')) {
            // Handle urgent workflows differently
        }
    });

// Pattern 3: Mix both - get context and metadata
Dynaflow::forWorkflow(Post::class, 'create')
    ->whenCompleted()
    ->execute(function (DynaflowContext $ctx, array $metadata) {
        $model = $ctx->model();
        $priority = $metadata['priority'] ?? 'normal';

        // Use both together
        $model->update(['priority' => $priority]);
    });
```

### Use Cases for Metadata

- **Priority tracking** - Mark workflows as high/low priority
- **Source tracking** - Track where the workflow originated (API, web, CLI)
- **Reference IDs** - Store external system references
- **Custom tags** - Add tags for filtering and reporting
- **Routing hints** - Provide hints for custom routing logic
- **Audit trail** - Store contextual information for compliance

## Hook Types

### Completion Hooks

Run when a workflow reaches a final step (any final step).

```php
use RSE\DynaFlow\Facades\Dynaflow;
use RSE\DynaFlow\Support\DynaflowContext;

Dynaflow::builder()
    ->forWorkflow($topic, $action)
    ->whenCompleted()
    ->execute(function (DynaflowContext $ctx) {
        // Access all context data
        $ctx->instance;     // DynaflowInstance
        $ctx->user;         // User who executed
        $ctx->decision;     // Decision string ('approved', 'rejected', etc.)
        $ctx->sourceStep;   // Previous step
        $ctx->targetStep;   // Final step reached
        $ctx->notes;        // Optional notes
        $ctx->execution;    // DynaflowStepExecution record

        // Helper methods
        $ctx->model();           // Get the model being worked on
        $ctx->pendingData();     // Get pending changes
        $ctx->workflowStatus();  // Get workflow status
        $ctx->duration();        // Get execution duration (seconds)
        $ctx->meta('key');       // Get metadata value by key
        $ctx->meta();            // Get all metadata as array

        // Apply changes based on final step or decision
        if ($ctx->instance->isApproved()) {
            $ctx->model()->update($ctx->pendingData());
        }
    });
```

**Context Properties:**
- `instance` - The DynaflowInstance
- `user` - User who executed the transition
- `decision` - Freeform decision string
- `sourceStep` - The step we came from
- `targetStep` - The step we transitioned to (final step for completion)
- `execution` - The DynaflowStepExecution record created
- `notes` - Optional notes provided
- `data` - Custom context data array

**Helper Methods:**
- `model()` - Get the model being worked on
- `pendingData()` - Get pending changes from dynaflow_data table
- `workflowStatus()` - Get the workflow status
- `duration()` - Get execution duration in seconds
- `meta($key)` - Get metadata value by key (returns null if not found)
- `meta()` - Get all metadata as an array
- `topic()` - Get the workflow topic
- `action()` - Get the workflow action
- `isTransition()` - Check if this is a transition (vs initial state)
- `isCompleted()` - Check if workflow reached final step
- `isBypassed()` - Check if workflow was auto-completed via bypass

### Cancellation Hooks

Run when a workflow is cancelled (via `cancelWorkflow()` or rejected final step).

```php
Dynaflow::builder()
    ->forWorkflow($topic, $action)
    ->whenCancelled()
    ->execute(function (DynaflowContext $ctx) {
        // Access cancellation context
        $reason = $ctx->decision;  // 'rejected', 'cancelled', 'withdrawn', etc.
        $notes = $ctx->notes;

        // Clean up resources
        // Notify users
        // Log cancellation
    });
```

**Note:** `onReject()` has been removed. Use `->whenCancelled()` for all cancellation scenarios. Check `$ctx->decision` to determine the specific reason.

### Before Trigger Hooks

Run before a workflow is triggered. Return `false` to skip the workflow.

```php
use RSE\DynaFlow\Facades\Dynaflow;

Dynaflow::builder()
    ->forWorkflow($topic, $action)
    ->beforeStarting()
    ->execute(function ($workflow, $model, $data, $user) {
        // Custom skip logic
        if ($shouldSkipWorkflow) {
            return false;  // Skip workflow, apply changes directly
        }
        return true;  // Continue with workflow
    });
```

**Note:** This hook does NOT use DynaflowContext (it runs before workflow creation).

### Step Hooks

Run before or after specific steps execute.

```php
use RSE\DynaFlow\Facades\Dynaflow;

// Before step execution (can block by returning false)
Dynaflow::builder()
    ->beforeTransitionTo('manager_review')
    ->execute(function (DynaflowContext $ctx) {
        if ($ctx->user->on_leave) {
            return false;  // Block execution
        }
        return true;
    });

// After step execution
Dynaflow::builder()
    ->afterTransitionTo('manager_review')
    ->execute(function (DynaflowContext $ctx) {
        // Log, notify, or perform side effects
        Log::info('Step executed', [
            'step' => $ctx->targetStep->name,
            'decision' => $ctx->decision,
            'duration' => $ctx->duration()
        ]);
    });
```

### Transition Hooks

Run when transitioning between steps. Can block transitions by returning false.

```php
use RSE\DynaFlow\Facades\Dynaflow;

Dynaflow::builder()
    ->whenTransitioning()
    ->between('manager_review', 'final_approval')
    ->execute(function (DynaflowContext $ctx) {
        // Validate transition conditions
        if ($ctx->model()->amount > 10000) {
            return true;  // Allow transition
        }
        return false;  // Block transition
    });

// Scoped: only runs for this workflow ('*' allowed for topic or action).
// Unscoped hooks (Dynaflow::builder()) run for every workflow.
Dynaflow::forWorkflow(Post::class, '*')
    ->whenTransitioning()
    ->between('review', 'approval')
    ->execute(function (DynaflowContext $ctx) {
        // Runs only for Post workflows, any action
    });

// Wildcard patterns supported
Dynaflow::builder()
    ->whenTransitioning()
    ->from('*')
    ->to('final_approval')
    ->execute(function (DynaflowContext $ctx) {
        // Runs for ANY transition to final_approval
    });

Dynaflow::builder()
    ->whenTransitioning()
    ->from('manager_review')
    ->to('*')
    ->execute(function (DynaflowContext $ctx) {
        // Runs for ANY transition from manager_review
    });
```

### Step Activated Hooks

Run when a step becomes the current step (after workflow trigger or transition).

**Scoped by workflow (recommended):**
```php
// Specific workflow and step
Dynaflow::builder()
    ->forWorkflow(Post::class, 'update')
    ->whenStepActivated('manager_review')
    ->execute(function (Post $model, User $user) {
        // Only for Post update workflows, manager_review step
        Mail::to($user)->send(new ReviewRequired($model));
    });

// All steps in a specific workflow
Dynaflow::builder()
    ->forWorkflow(Post::class, 'update')
    ->whenStepActivated('*')
    ->execute(function (Post $model, $step) {
        Log::info("Post update step activated", ['step' => $step->key, 'post' => $model->id]);
    });

// Specific step across all workflows
Dynaflow::builder()
    ->forWorkflow('*', '*')
    ->whenStepActivated('manager_review')
    ->execute(function ($instance, $step, $user) {
        // Notify assignees for manager_review step in any workflow
        $assignees = $step->assignees()->with('assignable')->get();
        Notification::send($assignees->pluck('assignable'), new StepPendingNotification($instance));
    });
```

**Global shortcut (all workflows):**
```php
// Global - all steps in all workflows
Dynaflow::builder()
    ->whenStepActivated('*')
    ->execute(function ($instance, $step) {
        // Start SLA timer
        $instance->update(['step_started_at' => now()]);
    });
```

**Use cases:**
- Notify step assignees
- Start SLA timers
- Log step transitions
- Trigger workflow-specific automations
- Trigger external integrations

## Registering Hooks

### In Service Provider

Register hooks in `AppServiceProvider::boot()`:

```php
use RSE\DynaFlow\Facades\Dynaflow;
use RSE\DynaFlow\Support\DynaflowContext;
use App\Models\Post;

public function boot()
{
    // CREATE action
    Dynaflow::builder()
        ->forWorkflow(Post::class, 'create')
        ->whenCompleted()
        ->execute(function (DynaflowContext $ctx) {
            $post = Post::create($ctx->pendingData());
            $ctx->instance->update(['model_id' => $post->id]);
        });

    // UPDATE action
    Dynaflow::builder()
        ->forWorkflow(Post::class, 'update')
        ->whenCompleted()
        ->execute(function (DynaflowContext $ctx) {
            $ctx->model()->update($ctx->pendingData());
        });

    // DELETE action
    Dynaflow::builder()
        ->forWorkflow(Post::class, 'delete')
        ->whenCompleted()
        ->execute(function (DynaflowContext $ctx) {
            $ctx->model()->delete();
        });

    // CUSTOM action - publish
    Dynaflow::builder()
        ->forWorkflow(Post::class, 'publish')
        ->whenCompleted()
        ->execute(function (DynaflowContext $ctx) {
            $ctx->model()->update([
                'status' => 'published',
                'published_at' => now(),
            ]);
        });

    // Cancellation hook
    Dynaflow::builder()
        ->forWorkflow(Post::class, 'create')
        ->whenCancelled()
        ->execute(function (DynaflowContext $ctx) {
            Log::info('Workflow cancelled', [
                'reason' => $ctx->decision,
                'notes' => $ctx->notes
            ]);
        });
}
```

### Wildcard Support

Use wildcards to register hooks for multiple topics or actions:

```php
// All actions for Post
Dynaflow::builder()
    ->forWorkflow(Post::class, '*')
    ->whenCompleted()
    ->execute(function (DynaflowContext $ctx) {
        Cache::forget("post_{$ctx->model()->id}");
    });

// All topics for create action
Dynaflow::builder()
    ->forWorkflow('*', 'create')
    ->whenCompleted()
    ->execute(function (DynaflowContext $ctx) {
        activity()->log('Model created via workflow');
    });

// All topics and actions
Dynaflow::builder()
    ->forWorkflow('*', '*')
    ->whenCompleted()
    ->execute(function (DynaflowContext $ctx) {
        // Global completion handler
    });
```

## Hook Execution Order

Hooks execute in this order:

1. **Before Trigger** - Can skip workflow
2. **Before Step** - Can block step execution
3. **Transition** - Can block transitions
4. **After Step** - Cannot block (side effects only)
5. **Completion/Cancellation** - Final action

Within each hook type, hooks are executed in order:
1. `*::*` (global wildcards)
2. `$topic::*` (topic wildcards)
3. `*::$action` (action wildcards)
4. `$topic::$action` (specific hooks)

## Pattern A: End-State Steps

Use multiple final steps for self-documenting workflows:

```php
use RSE\DynaFlow\Facades\Dynaflow;

// Setup: Create "Approved" and "Rejected" final steps
$approvedStep = DynaflowStep::create([
    'key' => 'approved',
    'name' => ['en' => 'Approved'],
    'is_final' => true,
    'workflow_status' => 'approved'
]);

$rejectedStep = DynaflowStep::create([
    'key' => 'rejected',
    'name' => ['en' => 'Rejected'],
    'is_final' => true,
    'workflow_status' => 'rejected'
]);

// Hook: Handle based on which final step was reached
Dynaflow::builder()
    ->forWorkflow(Post::class, 'update')
    ->whenCompleted()
    ->execute(function (DynaflowContext $ctx) {
        if ($ctx->targetStep->key === 'approved') {
            $ctx->model()->update($ctx->pendingData());
        }
        // whenCompleted hook also runs for rejected steps — check targetStep to differentiate
    });

// Or use afterTransitionTo hooks for specific steps
Dynaflow::builder()
    ->whenTransitioning()
    ->to('approved')
    ->execute(function (DynaflowContext $ctx) {
        $ctx->model()->update($ctx->pendingData());
    });

Dynaflow::builder()
    ->whenTransitioning()
    ->to('rejected')
    ->execute(function (DynaflowContext $ctx) {
        Mail::to($ctx->instance->triggeredBy)->send(
            new RequestRejected($ctx->notes)
        );
    });
```

## Pattern B: Simple Cancellation

Use `cancelWorkflow()` for simpler workflows:

```php
// No "Rejected" step needed - just cancel from controller
$engine->cancelWorkflow(
    instance: $instance,
    user: auth()->user(),
    decision: 'rejected',
    notes: $request->reason
);

// Hook handles cancellation
Dynaflow::builder()
    ->forWorkflow(Post::class, 'update')
    ->whenCancelled()
    ->execute(function (DynaflowContext $ctx) {
        Mail::to($ctx->instance->triggeredBy)->send(
            new RequestRejected($ctx->notes)
        );
    });
```

## Working with Context Data

### Accessing Pending Changes

```php
Dynaflow::builder()
    ->forWorkflow(Post::class, 'update')
    ->whenCompleted()
    ->execute(function (DynaflowContext $ctx) {
        $pendingData = $ctx->pendingData();  // ['title' => '...', 'content' => '...']

        // Apply changes
        $ctx->model()->update($pendingData);
    });
```

### Custom Context Data

Pass custom data when transitioning:

```php
// In controller
$engine->transitionTo(
    instance: $instance,
    targetStep: $approvedStep,
    user: auth()->user(),
    decision: 'approved',
    notes: 'LGTM',
    context: ['ip_address' => $request->ip(), 'reason_code' => 'A1']
);

// In hook
Dynaflow::builder()
    ->forWorkflow(Post::class, 'create')
    ->whenCompleted()
    ->execute(function (DynaflowContext $ctx) {
        $ipAddress = $ctx->get('ip_address');
        $reasonCode = $ctx->get('reason_code');

        AuditLog::create([
            'action' => 'approved',
            'ip' => $ipAddress,
            'code' => $reasonCode
        ]);
    });
```

### Checking Workflow Information

```php
Dynaflow::builder()
    ->forWorkflow('*', '*')
    ->whenCompleted()
    ->execute(function (DynaflowContext $ctx) {
        $topic = $ctx->topic();          // "App\Models\Post"
        $action = $ctx->action();        // "update"
        $status = $ctx->workflowStatus(); // "approved"
        $duration = $ctx->duration();    // seconds

        Log::info("Workflow completed", [
            'topic' => $topic,
            'action' => $action,
            'status' => $status,
            'duration' => $duration,
            'from_step' => $ctx->sourceStep->name,
            'to_step' => $ctx->targetStep->name
        ]);
    });
```

## Advanced Patterns

### Conditional Logic Based on Decision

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

### Multi-Step Context

Access previous steps' information:

```php
Dynaflow::builder()
    ->forWorkflow(Post::class, 'create')
    ->whenCompleted()
    ->execute(function (DynaflowContext $ctx) {
        // Get all executions for this instance
        $executions = $ctx->instance->executions;

        foreach ($executions as $execution) {
            Log::info('Step executed', [
                'step' => $execution->step->name,
                'decision' => $execution->decision,
                'duration' => $execution->duration,
                'by' => $execution->executedBy->name
            ]);
        }

    // Create the post
    Post::create($ctx->pendingData());
});
```

### Notifications

```php
Dynaflow::builder()
    ->forWorkflow(Post::class, 'update')
    ->whenCompleted()
    ->execute(function (DynaflowContext $ctx) {
        // Notify requester
        Mail::to($ctx->instance->triggeredBy)->send(
            new RequestApproved($ctx)
        );

        // Notify all approvers
        foreach ($ctx->instance->executions as $execution) {
            if ($execution->decision === 'approved') {
                Mail::to($execution->executedBy)->send(
                    new ThankYouForApproving($ctx)
                );
            }
        }
    });

Dynaflow::builder()
    ->forWorkflow(Post::class, 'update')
    ->whenCancelled()
    ->execute(function (DynaflowContext $ctx) {
        Mail::to($ctx->instance->triggeredBy)->send(
            new RequestRejected($ctx)
        );
    });
```

## Testing Hooks

```php
use RSE\DynaFlow\Facades\Dynaflow;
use RSE\DynaFlow\Support\DynaflowContext;

test('completion hook creates post', function () {
    // Register hook
    Dynaflow::builder()
        ->forWorkflow(Post::class, 'create')
        ->whenCompleted()
        ->execute(function (DynaflowContext $ctx) {
            Post::create($ctx->pendingData());
        });

    // Create instance with mock context
    $instance = DynaflowInstance::factory()->create();
    $ctx = new DynaflowContext(
        instance: $instance,
        targetStep: DynaflowStep::factory()->create(['is_final' => true]),
        decision: 'approved',
        user: User::factory()->create(),
        sourceStep: DynaflowStep::factory()->create()
    );

    // Execute hook
    app(DynaflowHookManager::class)->runCompleteHooks($ctx);

    // Assert post was created
    expect(Post::count())->toBe(1);
});
```

## Summary

- **All hooks now receive `DynaflowContext`** for complete transition information
- **Decision is freeform** - use any string value that fits your domain
- **Both patterns supported** - End-state steps OR simple cancellation
- **Hooks execute in order** - Global → Topic → Action → Specific
- **Context helpers** - Easy access to model, data, duration, status
