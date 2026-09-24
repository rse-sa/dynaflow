---
name: dynaflow
description: Reference for rse-sa/dynaflow, the headless Laravel engine for multi-step approval workflows. Use when code touches Dynaflow models, DynaflowEngine, the UsesDynaflow trait / processDynaflow(), workflow hooks (Dynaflow::builder()), step types or action handlers, bypass exceptions, or AI/expression decision routing, in an app that requires rse-sa/dynaflow.
---

# DynaFlow - Dynamic Workflow Management

**Package**: `rse-sa/dynaflow` (headless: no admin UI, routes, or controllers; the app builds its own. It ships only an email notification view and a `<x-dynaflow-steps>` step-diagram Blade component). **Requires**: Laravel >= 10.

DynaFlow adds multi-step approval workflows to any Eloquent model operation (create, update, delete, or custom actions). Workflows are action-agnostic and polymorphic; behavior is defined through hooks, whose callback parameters resolve by type hint, name, or position. Exception users can bypass (skip or auto-complete) workflows.

### Step Types
**Stateful** (require human approval):
- `approval`, `form`, `review`, `multi_choice`

**Stateless** (auto-execute):
- `action`, `notification`, `http`, `script`, `decision`, `timer`, `delay`, `parallel`, `join`, `sub_workflow`, `conditional`

Any other `type` acts like a stateful step. With `dynaflow.step_types.strict` on, unknown types throw `InvalidArgumentException` on save; extra types go in `config('dynaflow.step_types')`.

### Built-in Features
- Dynamic placeholders (`{{model.field}}`)
- Expression-based/script/AI decision routing
- Parallel execution branches
- Email/HTTP/delay handlers
- Complete audit trail with duration tracking
- Field filtering (monitored/ignored fields)
- Step ordering (`order` column)
- Inactive steps (auto-skip with `active=false`)
- Contextual workflow selection (resolver callback picks which Dynaflow to run)

## Key Models

```
Dynaflow - Workflow definition (topic + action)
DynaflowStep - Individual step with type/handler
DynaflowInstance - Execution instance
DynaflowStepExecution - Step execution audit
DynaflowData - Pending changes storage
DynaflowStepAssignee - User/role assignments
DynaflowException - Bypass exceptions
DynaflowParallelExecution - Parallel fork/join tracking
```

## Basic Integration

**Controller trait**: `UsesDynaflow`  
**Model trait**: `HasDynaflows` (optional; adds `hasPendingDynaflow()` etc.)

**Trigger workflow** (`$user` defaults to `auth()->user()`):
```php
$result = $this->processDynaflow($topic, $action, $model, $data, $user, $metadata);
return $this->dynaflowResponse($result);
```

**Register hooks** (in AppServiceProvider):
```php
Dynaflow::builder()->forWorkflow($topic, $action)->whenCompleted()->execute(fn(DynaflowContext $ctx) => ...);
Dynaflow::builder()->forWorkflow($topic, $action)->whenCancelled()->execute(fn(DynaflowContext $ctx) => ...);
```

**Execute transitions**:
```php
$engine->transitionTo($instance, $targetStep, $user, $decision, $notes, $context);
$engine->cancelWorkflow($instance, $user, $decision, $notes);
```

## DynaflowContext Properties

All hooks receive `DynaflowContext` with:
- `instance`: DynaflowInstance
- `user`: User who executed
- `decision`: Freeform string
- `sourceStep`: Previous step
- `targetStep`: Current step
- `execution`: DynaflowStepExecution
- `notes`: Optional notes
- `data`: Custom context array

**Helper methods**:
- `model()`: Get model being worked on
- `pendingData()`: Get pending changes
- `workflowStatus()`: Get workflow status
- `duration()`: Execution duration in minutes (from the execution record)
- `isBypassed()`: Check if bypassed
- `get($key, $default)`: Read a key from `data`
- `isTransition()`, `isCompleted()`: What kind of event this is
- `topic()`, `action()`: The workflow's topic and action
- `meta($key = null)`: Instance metadata

## Selective Documentation Loading

Load only the reference file the task needs (paths relative to this skill's folder):

- `refs/quickstart.md`: installation, first workflow
- `refs/hooks.md`: hook system
- `refs/actions.md`: action handlers, step types, placeholders
- `refs/extras.md`: contextual selection, inactive steps, field filtering, duration limits, bypass, events
- `refs/integration.md`: controller setup, workflow execution, transitions

## Common Patterns

**Status Management**:
Use `DynaflowStatus` enum cases instead of hardcoded strings:
- Set status: `$instance->update(['status' => DynaflowStatus::APPROVED->value])`
- Check status: `$instance->isClosed()` — workflow finished (any outcome)
- Check status: `$instance->isApproved()` — successful completion
- Check status: `$instance->isRejected()` — rejected
- Check status: `$instance->isTerminated()` — cancelled OR rejected OR auto-rejected
- `whenCompleted` runs for ALL final steps — check `$ctx->instance->status` inside hook
- `whenCancelled` only runs when `cancelWorkflow()` is explicitly called

**Simple approval workflow**:
1. Create workflow for topic/action
2. Create steps with transitions
3. Register a live assignee resolver (below), or store fixed `DynaflowStepAssignee` rows only for people who never change
4. Register completion hook to apply changes

**Assignees must be live**:
Who may act on a step is decided on every authorization check, never frozen when the step activates. Resolve from the current roles/permissions/org chart so a changed permission, a new person in the role, or a manager who resigned or is on leave takes effect immediately on already-open steps:
```php
Dynaflow::forWorkflow(PurchaseOrder::class, 'approve')
    ->resolveAssigneesUsing()
    ->execute(fn (DynaflowStep $step, DynaflowInstance $instance) => User::permission("approve.{$step->key}")->get());
```
Resolvers may return a collection, models or ids. Return `null` to fall back to stored rows; return an empty list to mean "nobody yet".
No assignees means nobody can act: the instance stays pending on the step until someone qualifies, and `RSE\DynaFlow\Events\StepAwaitingAssignee` fires on activation so the app can alert or escalate. Do not add a fallback that lets any user approve.

Snapshot mode (approvers frozen at activation, e.g. an SAP-style "no retro approver swap" policy) is an opt-in policy, not the default: store rows in a `whenStepActivated` hook and make the resolver return `null` for tenants that chose it. Offer it as a setting, and pair it with delegation so a vacation does not stall the step.

**Stateless automation**:
1. Set step `type` to stateless (e.g., `notification`, `http`)
2. Set `action_handler` and `action_config`
3. Auto-executes when reached, continues to next step

**Multi-outcome workflows**:
Create multiple final steps with `is_final=true` and different `workflow_status` values (e.g., `approved`, `rejected`)

**Bypass for admins**:
Create `DynaflowException` for user or use `Dynaflow::forWorkflow($topic, $action)->resolveExceptionUsing()->execute($callback)` (or `->globally()->resolveExceptionUsing()` for global)

**Field filtering**:
Set `monitored_fields` (whitelist) or `ignored_fields` (blacklist) on workflow

**Inactive steps**:
Set `active=false` on a step to auto-skip it (must have exactly 1 outgoing transition)

**Contextual workflow selection**:
Use `resolveWorkflowUsing()` to pick different Dynaflows for same topic/action based on model attributes

## Anti-Patterns

**Don't**:
- Hard-code step transitions in controllers (use hooks)
- Create workflows without final steps
- Forget to check `isBypassed()` in hooks for exception users
- Use same topic/action for different workflow types (use different topics instead)
- Give an inactive step multiple outgoing transitions (ambiguous skip → exception)
- Make an activation-time snapshot in `dynaflow_step_assignees` the only authorization source: it goes stale when permissions change. Resolve live with `resolveAssigneesUsing()`, and keep snapshot as an opt-in per-tenant policy (see "Assignees must be live")
- Treat an empty assignee list as "anyone may act"
- Use `{{env:*}}` placeholders (removed; they leaked secrets). Use `{{config:*}}` for safe values

## Engine Methods

**DynaflowEngine**:
- `transitionTo($instance, $targetStep, $user, $decision, $notes, $context)` - Advance workflow
- `cancelWorkflow($instance, $user, $decision, $notes, $context)` - Cancel/reject workflow (`$context['status']` sets the final status)

**DynaflowValidator** (`app(DynaflowValidator::class)`):
- `canUserExecuteStep($step, $user, $instance = null)` - Check authorization

**Facades/Manager**:
- `Dynaflow::builder()` - Get hook builder instance
- `Dynaflow::builder()->forWorkflow($topic, $action)` - Scope to workflow
- `Dynaflow::builder()->whenCompleted()->execute($callback)` - Completion hooks
- `Dynaflow::builder()->whenCancelled()->execute($callback)` - Cancellation hooks
- `Dynaflow::builder()->beforeTriggering()->execute($callback)` - Before trigger hooks
- `Dynaflow::builder()->afterTriggering()->execute($callback)` - After trigger hooks
- `Dynaflow::builder()->beforeTransitionTo($stepKey)->execute($callback)` - Before transition hooks
- `Dynaflow::builder()->afterTransitionTo($stepKey)->execute($callback)` - After transition hooks
- `Dynaflow::builder()->transition()->from($from)->to($to)->execute($callback)` - Transition hooks
- `Dynaflow::builder()->whenStepActivated($stepKey)->execute($callback)` - Step activation hooks
- `Dynaflow::builder()->authorizeStepUsing()->execute($callback)` - Authorization hooks
- `Dynaflow::builder()->resolveExceptionUsing()->execute($callback)` - Exception hooks
- `Dynaflow::builder()->resolveAssigneesUsing()->execute($callback)` - Assignee hooks
- `Dynaflow::builder()->resolveWorkflowUsing()->execute($callback)` - Workflow selection resolver
- `Dynaflow::forWorkflow($topic, $action)->resolveWorkflowUsing()->execute($callback)` - Scoped workflow resolver
- `Dynaflow::registerAction($name, $handler)` - Register action handler
- `Dynaflow::registerScript($name, $callback)` - Register script
- `Dynaflow::registerAIResolver($name, $resolver)` - Register AI resolver
- `Dynaflow::willBypass($topic, $action, $user)` - Check if this user would bypass the workflow

Old code may use the deprecated flat facade API (`onComplete`, `onCancel`, `beforeTrigger`, `afterTrigger`, `onStepActivated`, `exceptionUsing`, ...). It still works; write new code with `Dynaflow::builder()`.

## Behavior Notes

- Most hook data is on `DynaflowContext`.
- Hooks accept `*` wildcards for topic/action.
- `decision` is a freeform string, not an enum.
- Stateless steps auto-execute in a chain until a stateful step is reached.
- Placeholders differ: `{{placeholder}}` in action configs, `{placeholder}` in notification templates.
- Reaching a step with `is_final=true` sets the workflow status; don't set it by hand.
