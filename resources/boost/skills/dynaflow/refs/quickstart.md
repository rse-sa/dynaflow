# Quick Start Reference

## Installation

```bash
composer require rse-sa/dynaflow
php artisan vendor:publish --tag=dynaflow-migrations
php artisan migrate
```

## Step 1: Register Hooks

In `AppServiceProvider::boot()` - **use flexible parameters (type hints, names, or positions):**

```php
use RSE\DynaFlow\Facades\Dynaflow;

// Flexible parameters - use what you need, in any order
Dynaflow::builder()
    ->forWorkflow(Post::class, 'create')
    ->whenCompleted()
    ->execute(function (array $data, $instance) {
        $post = Post::create($data);
        $instance->update(['model_id' => $post->id]);
    });

Dynaflow::builder()
    ->forWorkflow(Post::class, 'update')
    ->whenCompleted()
    ->execute(function (Post $model, array $data) {
        $model->update($data);
    });

Dynaflow::builder()
    ->forWorkflow(Post::class, 'delete')
    ->whenCompleted()
    ->execute(function (Post $model) {
        $model->delete();
    });

Dynaflow::builder()
    ->forWorkflow(Post::class, '*')
    ->whenCancelled()
    ->execute(function ($decision, $notes) {
        Log::info("Cancelled: {$decision}", ['notes' => $notes]);
    });
```

## Step 2: Add Trait to Controller

```php
use RSE\DynaFlow\Traits\UsesDynaflow;

class PostController extends Controller
{
    use UsesDynaflow;

    public function store(Request $request)
    {
        $result = $this->processDynaflow(
            topic: Post::class,
            action: 'create',
            model: null,
            data: $request->validated()
        );

        return $this->dynaflowResponse($result);
    }

    public function update(Request $request, Post $post)
    {
        $result = $this->processDynaflow(
            topic: Post::class,
            action: 'update',
            model: $post,
            data: $request->validated()
        );

        return $this->dynaflowResponse($result);
    }
}
```

## Step 3: Create Workflow

```php
use RSE\DynaFlow\Models\Dynaflow;
use RSE\DynaFlow\Models\DynaflowStep;

$workflow = Dynaflow::create([
    'name' => ['en' => 'Post Approval'],
    'topic' => Post::class,
    'action' => 'create',
    'active' => true,
]);

$step1 = DynaflowStep::create([
    'dynaflow_id' => $workflow->id,
    'key' => 'manager_review',
    'name' => ['en' => 'Manager Review'],
    'type' => 'approval',
    'order' => 1,
]);

$step2 = DynaflowStep::create([
    'dynaflow_id' => $workflow->id,
    'key' => 'notify_requester',
    'name' => ['en' => 'Notify Requester'],
    'type' => 'notification',
    'action_handler' => 'email',
    'action_config' => [
        'to' => '{{model.user.email}}',
        'subject' => 'Request approved',
        'body' => 'Your post was approved.',
    ],
    'order' => 2,
    'is_final' => true,
]);

$step1->allowedTransitions()->attach($step2->id);
```

## Workflow Behavior

**Without workflow**: Hook runs immediately
**With workflow**: Changes held pending, workflow instance created

## Custom Actions

```php
public function publish(Post $post)
{
    $result = $this->processDynaflow(
        topic: Post::class,
        action: 'publish',
        model: $post,
        data: ['published_at' => now()]
    );

    return $this->dynaflowResponse($result);
}

// Hook
Dynaflow::builder()
    ->forWorkflow(Post::class, 'publish')
    ->whenCompleted()
    ->execute(function (DynaflowContext $ctx) {
        $ctx->model()->update(['status' => 'published', 'published_at' => now()]);
});
```

## Bypass for Admins

```php
use RSE\DynaFlow\Models\DynaflowException;

DynaflowException::create([
    'dynaflow_id' => $workflow->id,
    'exceptionable_type' => User::class,
    'exceptionable_id' => $adminUser->id,
]);
```
