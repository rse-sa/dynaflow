# Advanced Features Reference

## Contextual Workflow Selection

Multiple `Dynaflow` records can share the same `(topic, action)`. A resolver callback picks which one to run at runtime.

```php
Dynaflow::forWorkflow(Asset::class, 'update')
    ->resolveWorkflowUsing()
    ->execute(function (Asset $model) {
        return match(true) {
            $model->location_id === $locationA->id => Dynaflow::find(LOCATION_A_WORKFLOW_ID),
            $model->location_id === $locationB->id => Dynaflow::find(LOCATION_B_WORKFLOW_ID),
            default => null, // null → default topic+action query
        };
    });
```

Use `->globally()->resolveWorkflowUsing()->execute($cb)` for a global resolver.

**Resolution:** resolver callback → default DB query.

---

## Inactive Steps

Set `active = false` on a `DynaflowStep` to have the engine automatically skip it.

**Rules:**
- Inactive step must have exactly one outgoing transition (zero or multiple → exception)
- A `bypassed=true, decision='skipped'` execution record is created for audit trail
- `whenStepActivated` hooks still run; chains of inactive steps are handled recursively

```php
$step->update(['active' => false]);  // skip this step
$step->isSkippable();                // returns true when active = false
```

**Example:** A → B(inactive) → C → Final: transitioning to B auto-advances to C.

---

## Field Filtering

### Monitored Fields (Whitelist)

Only trigger if specific fields change:

```php
$workflow = Dynaflow::create([
    'topic' => Post::class,
    'action' => 'update',
    'monitored_fields' => ['title', 'content', 'status'],
]);
```

### Ignored Fields (Blacklist)

Skip if only certain fields change:

```php
$workflow = Dynaflow::create([
    'topic' => Post::class,
    'action' => 'update',
    'ignored_fields' => ['view_count', 'last_seen_at'],
]);
```

### Custom Logic

```php
Dynaflow::builder()
    ->forWorkflow(Post::class, 'update')
    ->beforeTriggering()
    ->execute(function ($workflow, $model, $data, $user) {
        $metadataFields = ['view_count', 'likes_count'];
        $changedFields = array_keys(array_diff_assoc($data, $model->only(array_keys($data))));
        $onlyMetadata = empty(array_diff($changedFields, $metadataFields));

        if ($onlyMetadata) return false;
        if ($user->hasRole('admin') && count($data) === 1) return false;

        return true;
    });
```

## Pending Workflow Check

```php
// needs the HasDynaflows trait on the model
if ($post->hasPendingDynaflow()) {
    // block edits or show a "pending approval" state
}
```

## Duration Limits & Notifications

### Step Duration

```php
$step = DynaflowStep::create([
    'key' => 'manager_review',
    'metadata' => [
        'max_duration_to_reject' => 24,  // Hours
        'max_duration_to_accept' => 48,
        'timeout_route' => 'director',   // optional accept target (step key)
    ],
]);
```

Enforced by `dynaflow:process-expired-steps` (`--dry-run` supported). The package registers it but does not schedule it; the app must: `Schedule::command('dynaflow:process-expired-steps')->everyFifteenMinutes()->withoutOverlapping();`

- Time counts from `step_started_at`. Reject wins when both limits have passed.
- Reject: `cancelWorkflow()` with decision and status `auto_rejected`.
- Accept: `transitionTo(..., authorize: false)` with decision `auto_approved` to `timeout_route`, or the only allowed transition. When it's ambiguous, the instance is skipped and a warning is logged.
- Actor defaults to `triggeredBy`. Override: `StepTimeoutProcessor::resolveActorUsing(fn ($instance, $step) => $systemUser)`.
- Full override: `StepTimeoutProcessor::handleUsing(fn ($instance, $step, string $outcome) => ...)` (`'reject'|'accept'`).
- `RSE\DynaFlow\Events\StepExpired` fires before handling. Each instance is locked and re-checked, and runs in `JobTenantResolver` tenant context.

### Email Notifications

Sent to the step's assignees (`DynaflowStepAssignee`) through Laravel notifications when the matching flag is on (`notify_on_approve`, `notify_on_reject`, `notify_on_edit_request`).

```php
$step = DynaflowStep::create([
    'metadata' => [
        'notify_on_approve' => true,
        'notify_on_reject' => true,
        'notification_subject' => [
            'en' => 'Step {decision}: {step_name}',
        ],
        'notification_message' => [
            'en' => '{step_name} for {topic} was {decision} by {user_name}.',
        ],
    ],
]);
```

Notification placeholders use `{placeholder}`:
- `{step_name}`, `{decision}`, `{topic}`, `{action}`, `{workflow_name}`
- `{user_name}`, `{user_email}`, `{note}`, `{duration}` (minutes), `{duration_hours}`, `{executed_at}`
- `{model_type}`, `{model_id}`

## Bypass Modes

### Modes

1. `manual` (default) - Skip entirely, no instance
2. `direct_complete` - Jump to final step
3. `auto_follow` - Follow linear path
4. `custom_steps` - Specific steps

### Configuration

```php
$workflow->setBypassMode('direct_complete')->save();
$workflow->setBypassMode('custom_steps', ['manager_review', 'approved'])->save();

// Or metadata
$workflow->update([
    'metadata' => [
        'bypass' => ['mode' => 'auto_follow']
    ]
]);
```

### Detect in Hooks

```php
Dynaflow::builder()
    ->forWorkflow(Post::class, 'update')
    ->whenCompleted()
    ->execute(function (DynaflowContext $ctx) {
        if ($ctx->isBypassed()) {
            Log::info('Auto-approved');
        }
        $ctx->model()->update($ctx->pendingData());
    });
```

### Check Before Trigger

```php
if (Dynaflow::willBypass(Post::class, 'update', $user)) {
    // Show "Auto-approved" badge
}
```

### Scoped Authorization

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

// All Post workflows
Dynaflow::builder()
    ->forWorkflow(Post::class, '*')
    ->authorizeStepUsing()
    ->execute(function ($step, $user, $instance) {
        return $user->canAccessPost($instance->model);
    });

// Global (all workflows) - or use authorizeStepUsing() shortcut
Dynaflow::builder()
    ->authorizeStepUsing()
    ->execute(function ($step, $user, $instance) {
        return $user->hasRole('admin');
    });
```

## Querying Workflows

```php
$pendingWorkflows = $post->pendingDynaflows();

if ($post->hasPendingDynaflow()) {
    // Handle pending
}

$preview = $post->getWithPendingChanges();
```

## Events

```php
use RSE\DynaFlow\Events\{DynaflowStarted, StepTransitioned, DynaflowCompleted, DynaflowCancelled, StepAwaitingAssignee, StepExpired};

Event::listen(DynaflowStarted::class, fn($event) => ...);
Event::listen(StepTransitioned::class, fn($event) => ...);
Event::listen(DynaflowCompleted::class, fn($event) => ...);
Event::listen(DynaflowCancelled::class, fn($event) => ...);
Event::listen(StepAwaitingAssignee::class, fn($event) => ...); // $event->instance, $event->step: human step activated, nobody assigned
Event::listen(StepExpired::class, fn($event) => ...);          // $event->outcome: 'reject' | 'accept'
```

`StepAwaitingAssignee` fires after `whenStepActivated` hooks, so rows those hooks store count. Check on demand with `app(DynaflowValidator::class)->hasAssignees($step, $instance)`.

## Multiple Workflows per Model

```php
// Regular updates
$this->processDynaflow(Post::class, 'update', $post, $data);

// Publishing workflow
$this->processDynaflow('PostPublishing', 'update', $post, $data);

// Separate hooks
Dynaflow::builder()
    ->forWorkflow(Post::class, 'update')
    ->whenCompleted()
    ->execute(fn($ctx) => $ctx->model()->update($ctx->pendingData()));

Dynaflow::builder()
    ->forWorkflow('PostPublishing', 'update')
    ->whenCompleted()
    ->execute(fn($ctx) => $ctx->model()->update([
    ...$ctx->pendingData(),
    'published_at' => now(),
]));
```

## Debug Logging

Enable in `.env`:

```env
DYNAFLOW_DEBUG=true
DYNAFLOW_LOG_CHANNEL=daily   # optional, defaults to app default channel
```

All entries are prefixed `[Dynaflow]` at `debug` level. Covers: trigger, workflow resolution, bypass detection, field filter, instance creation, step activation, hook advancement guard, inactive step skip, transition, execution record, authorization failure, workflow completion/cancellation, and every hook invocation.

**Key guard message** — when a `whenStepActivated` hook calls `transitionTo()` and advances the instance, the engine logs:

```
[Dynaflow] Step activation hook advanced instance — skipping engine continuation
```

This is expected; it means the engine correctly skipped its own post-hook continuation.

**Test isolation** — `DynaflowHookManager` is a singleton; call `reset()` in `setUp()` to clear hooks between tests:

```php
app(DynaflowHookManager::class)->reset();
```

## Workflow Status Management

### Recommended Status Cases

Use `DynaflowStatus` enum for type-safe status handling:

```php
use RSE\DynaFlow\Enums\DynaflowStatus;

DynaflowStatus::PENDING       // 'pending'       - Active workflow
DynaflowStatus::COMPLETED     // 'completed'     - Generic completion (legacy)
DynaflowStatus::APPROVED      // 'approved'      - Explicitly approved
DynaflowStatus::REJECTED      // 'rejected'      - Explicitly rejected
DynaflowStatus::AUTO_APPROVED // 'auto_approved' - Bypass mode
DynaflowStatus::AUTO_REJECTED // 'auto_rejected' - Timeout auto-reject
DynaflowStatus::CANCELLED     // 'cancelled'     - User cancelled
```

### Helper Methods - When to Use Each

| Method | Use When | Returns True For |
|--------|----------|------------------|
| `isPending()` | Checking if workflow is still active | `pending` |
| `isClosed()` | Checking if workflow reached ANY terminal state | NOT pending (completed, approved, rejected, cancelled, auto_approved, auto_rejected) |
| `isApproved()` | Checking if workflow completed successfully | `completed` OR `approved` OR `auto_approved` |
| `isRejected()` | Checking if workflow was rejected | `rejected` OR `auto_rejected` |
| `isTerminated()` | Checking if workflow ended negatively | `cancelled` OR `rejected` OR `auto_rejected` |
| `isCancelled()` | Checking specifically for user cancellation | `cancelled` only |
| `isAutoRejected()` | Checking specifically for timeout rejection | `auto_rejected` only |

```php
$instance->isPending();       // Workflow is still active/running
$instance->isClosed();        // Workflow is finished (any outcome)
$instance->isApproved();      // Workflow succeeded
$instance->isRejected();      // Workflow was rejected
$instance->isTerminated();    // Workflow ended negatively (cancelled OR rejected)
$instance->isCancelled();     // Specifically cancelled by user
$instance->isAutoRejected();  // Auto-rejected due to timeout
```

### Query Scopes

```php
DynaflowInstance::pending()->get();      // Still running
DynaflowInstance::closed()->get();       // Finished (any outcome)
DynaflowInstance::approved()->get();     // Successful outcomes
DynaflowInstance::rejected()->get();     // Rejected outcomes
DynaflowInstance::terminated()->get();   // Negative outcomes
```

### Static Enum Helpers

```php
DynaflowStatus::getSuccessStatuses(); // ['completed', 'approved', 'auto_approved']
DynaflowStatus::getFailureStatuses(); // ['rejected', 'auto_rejected', 'cancelled']
DynaflowStatus::isSuccessful($status);
DynaflowStatus::isFailure($status);
```

### Important: whenCompleted vs whenCancelled

| Hook | When It Runs |
|------|--------------|
| `whenCompleted` | Final step reached (`is_final=true`) — **any decision** |
| `whenCancelled` | Only when `cancelWorkflow()` **explicitly called** |

**Example:**
```php
// Final step with decision="rejected" → whenCompleted runs (NOT whenCancelled)
$engine->transitionTo($instance, $finalStep, $user, 'rejected');

// Explicit cancellation → whenCancelled runs
$engine->cancelWorkflow($instance, $user, 'rejected', 'Reason');
```

**Pattern:** Use `whenCompleted` for ALL final outcomes, check `$ctx->instance->status` inside hook.

## Configuration

Publish:
```bash
php artisan vendor:publish --tag=dynaflow-config
```

Options:
```php
return [
    'models'        => [/* instance, data, step_execution, parallel_execution, step_assignee, step_instance */],
    'step_types'    => ['strict' => false, 'stateful' => [], 'stateless' => []], // strict: unknown types throw on save
    'debug'         => env('DYNAFLOW_DEBUG', false),
    'log_channel'   => env('DYNAFLOW_LOG_CHANNEL', null),
];
```
