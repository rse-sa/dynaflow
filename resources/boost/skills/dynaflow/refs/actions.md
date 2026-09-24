# Action Handlers & Step Types Reference

## Step Types

**Stateful** (require human interaction):
- `approval` (default), `form`, `review`, `multi_choice`

**Stateless** (auto-execute):
- `action`, `notification`, `http`, `script`, `decision`, `timer`, `delay`, `parallel`, `join`, `sub_workflow`, `conditional`

`type` and `action_handler` are separate. Without `action_handler` the handler key is the type; `timer` and `delay` both resolve to the `delay` handler. Unknown types act like stateful steps, or throw on save when `dynaflow.step_types.strict` is on; add your own in `config('dynaflow.step_types')`.

## Built-in Handlers

### Email

```php
'action_handler' => 'email',
'action_config' => [
    'to' => '{{model.user.email}}',
    'subject' => 'Workflow Update',
    'body' => 'Hello {{model.user.name}}, request {{previous.decision}}.',
    'cc' => ['manager@example.com'],
    'bcc' => ['audit@example.com'],
    'template' => null, // optional Mailable class name; used instead of subject/body
]
```

Sender comes from the app's mail config; there are no from/reply-to keys.

### HTTP

```php
'action_handler' => 'http',
'action_config' => [
    'url' => 'https://api.example.com/webhook',
    'method' => 'POST',
    'headers' => [
        'Authorization' => 'Bearer {{config:services.api.token}}',
    ],
    'body' => [
        'event' => 'workflow_completed',
        'instance_id' => '{{instance.id}}',
        'decision' => '{{previous.decision}}',
    ],
    'timeout' => 30,
    'retries' => 3, // fixed 100ms between tries
]
```

### Delay

```php
// Duration
'action_handler' => 'delay',
'action_config' => [
    'duration' => 2,        // integer
    'unit' => 'hours',      // seconds, minutes (default), hours, days, weeks
]

// Until specific time
'action_handler' => 'delay',
'action_config' => [
    'until' => '{{model.review_at}}',  // ISO 8601
]
```

### Conditional

```php
'action_handler' => 'conditional',
'action_config' => [
    'conditions' => [
        [
            'field' => 'model.amount',
            'operator' => '>',
            'value' => 10000,
            'route_to' => 'director_approval',
        ],
        [
            'field' => 'model.is_urgent',
            'operator' => '==',
            'value' => true,
            'route_to' => 'fast_track',
        ],
    ],
    'default_route' => 'auto_approved',
]
```

Conditions are checked in order; the first match wins. There is no AND/OR nesting: each condition tests one field.

**Operators**: `==`, `===`, `!=`, `!==`, `>`, `<`, `>=`, `<=`, `contains`, `not_contains`, `starts_with`, `ends_with`, `matches`, `in`, `not_in`, `empty`, `not_empty`, `null`, `not_null`, `is_numeric`, `is_string`, `is_array`, `is_bool`

### Parallel (Fork)

```php
'action_handler' => 'parallel',
'action_config' => [
    'branches' => ['legal_review', 'finance_review', 'compliance_check'],
    'wait_for_all' => true,
]
```

### Join

```php
'action_handler' => 'join',
'action_config' => [
    'group_id' => null,  // Auto-detect
    'wait_for_all' => true,
    'timeout_minutes' => 60,
]
```

### Script

Register in AppServiceProvider:
```php
Dynaflow::registerScript('calculate-priority', function (DynaflowContext $ctx, array $params) {
    $amount = $ctx->model()->amount ?? 0;
    if ($amount > 100000) return 'route:executive_approval';
    return 'route:manager_approval';
});
```

Use in step:
```php
'action_handler' => 'script',
'action_config' => [
    'script' => 'calculate-priority',
    'params' => ['threshold' => 5000],
    'timeout_seconds' => 30,
]
```

Return values:
- `'route:step_key'` - Route to step
- `true` - Success, continue
- `false` - Failure
- `ActionResult` - Full control

### Sub-Workflow

```php
'action_handler' => 'sub_workflow',
'action_config' => [
    'topic' => 'App\\Models\\Invoice',
    'action' => 'create',
    'data' => [
        'order_id' => '{{model.id}}',
        'amount' => '{{model.total}}',
    ],
    'wait_for_completion' => false,
]
```

### Decision

**Expression mode**:
```php
'action_handler' => 'decision',
'action_config' => [
    'mode' => 'expression',
    'conditions' => [...],
    'default_route' => 'general_review',
]
```

**Script mode**:
```php
'action_handler' => 'decision',
'action_config' => [
    'mode' => 'script',
    'script' => 'route-by-complexity',
    'allowed_routes' => ['simple', 'complex', 'expert'],
]
```

**AI mode**:
```php
'action_handler' => 'decision',
'action_config' => [
    'mode' => 'ai',
    'provider' => 'openai',
    'prompt' => 'Route this {{workflow.action}} request...',
    'allowed_routes' => ['legal', 'finance', 'operations'],
    'model' => 'gpt-4',
    'temperature' => 0.1,
    'fallback_route' => 'manual_review',
]
```

## Placeholders

Use `{{placeholder}}` in action configs:

| Placeholder | Example |
|-------------|---------|
| `{{model.*}}` | `{{model.title}}`, `{{model.user.email}}` |
| `{{user.*}}` | `{{user.email}}`, `{{user.id}}` |
| `{{data.*}}` | `{{data.title}}` |
| `{{instance.*}}` | `{{instance.id}}`, `{{instance.status}}` |
| `{{workflow.*}}` | `{{workflow.name}}` |
| `{{step.*}}` | `{{step.name}}` |
| `{{context.*}}` | `{{context.priority}}`: reads the `$context` array passed to `transitionTo()` (its `variables` key when present) |
| `{{previous.*}}` | `{{previous.decision}}`, `{{previous.note}}`: the step execution record just written |
| `{{date:format}}` | `{{date:Y-m-d}}` |
| `{{config:key}}` | `{{config:app.name}}` |
| `{{env:KEY}}` | `{{env:APP_URL}}` |

Nested access: `{{model.department.manager.email}}`

## Custom Handlers

**Class-based**:
```php
use RSE\DynaFlow\Contracts\ActionHandler;
use RSE\DynaFlow\Contracts\ActionResult;

class SlackHandler implements ActionHandler
{
    public function execute(DynaflowStep $step, DynaflowContext $ctx): ActionResult
    {
        $config = $step->getActionConfigs();
        $resolver = app(PlaceholderResolver::class);
        
        $message = $resolver->resolve($config['message'], $ctx);
        Http::post(config('services.slack.webhook'), ['text' => $message]);
        
        return ActionResult::success(['sent' => true]);
    }
    
    public function getConfigSchema(): array { return ['type' => 'object']; }
    public function getLabel(): string { return 'Slack'; }
    public function getDescription(): string { return 'Send to Slack'; }
    public function getCategory(): string { return 'notification'; }
    public function getIcon(): string { return 'slack'; }
    public function getOutputSchema(): array { return ['sent' => 'boolean']; }
}

Dynaflow::registerAction('slack', SlackHandler::class);
```

**Closure-based**:
```php
Dynaflow::registerAction('log-audit', function (DynaflowStep $step, DynaflowContext $ctx) {
    Log::info('Audit', ['instance' => $ctx->instance->id]);
    return ActionResult::success();
});
```

## AI Resolvers

```php
use RSE\DynaFlow\Contracts\DecisionResolver;

class OpenAIResolver implements DecisionResolver
{
    public function resolve(string $prompt, array $allowedRoutes, array $options = []): string
    {
        $response = OpenAI::chat()->create([...]);
        $decision = trim($response->choices[0]->message->content);
        
        if (!in_array($decision, $allowedRoutes)) {
            throw new \RuntimeException("Invalid route: $decision");
        }
        
        return $decision;
    }
}

Dynaflow::registerAIResolver('openai', OpenAIResolver::class);
```

## Auto-Execution Flow

1. Stateless step activated
2. `whenStepActivated` hooks run
3. `AutoStepExecutor` resolves handler
4. Handler executes, returns `ActionResult`
5. Based on result:
   - `success` → Transition to next
   - `failed` → Log, stop
   - `waiting` → Schedule resume
   - `forked` → Spawn branches
   - `route_to` → Route to specific step
6. Continue if next step stateless

## Complete Example

```php
$workflow = Dynaflow::create([
    'name' => ['en' => 'Purchase Request'],
    'topic' => PurchaseRequest::class,
    'action' => 'create',
    'active' => true,
]);

// Conditional routing
$routeStep = DynaflowStep::create([
    'key' => 'route_by_amount',
    'type' => 'conditional',
    'action_handler' => 'conditional',
    'action_config' => [
        'conditions' => [
            ['field' => 'data.amount', 'operator' => '>', 'value' => 10000, 'route_to' => 'director'],
        ],
        'default_route' => 'manager',
    ],
    'order' => 1,
]);

// Stateful approvals
$managerStep = DynaflowStep::create(['key' => 'manager', 'type' => 'approval', 'order' => 2]);
$directorStep = DynaflowStep::create(['key' => 'director', 'type' => 'approval', 'order' => 2]);

// Stateless notification
$notifyStep = DynaflowStep::create([
    'key' => 'notify',
    'type' => 'notification',
    'action_handler' => 'email',
    'action_config' => [
        'to' => '{{model.requester.email}}',
        'subject' => 'Request {{previous.decision}}',
        'body' => 'Your request was {{previous.decision}}.',
    ],
    'order' => 3,
    'is_final' => true,
]);

$routeStep->allowedTransitions()->attach([$managerStep->id, $directorStep->id]);
$managerStep->allowedTransitions()->attach($notifyStep->id);
$directorStep->allowedTransitions()->attach($notifyStep->id);
```
