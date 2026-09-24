<?php

namespace RSE\DynaFlow\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use RSE\DynaFlow\DynaflowHookManager;
use RSE\DynaFlow\Events\StepAwaitingAssignee;
use RSE\DynaFlow\Models\Dynaflow;
use RSE\DynaFlow\Models\DynaflowStep;
use RSE\DynaFlow\Services\DynaflowEngine;
use RSE\DynaFlow\Tests\Models\TestModel;
use RSE\DynaFlow\Tests\Models\User;
use RSE\DynaFlow\Tests\TestCase;

class StepAwaitingAssigneeTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected TestModel $model;

    protected DynaflowStep $step;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([StepAwaitingAssignee::class]);

        $this->user  = User::factory()->create();
        $this->model = TestModel::factory()->create();

        $workflow   = Dynaflow::factory()->create(['topic' => $this->model->getMorphClass(), 'action' => 'update', 'active' => true]);
        $this->step = DynaflowStep::factory()->create(['dynaflow_id' => $workflow->id, 'key' => 'review']);
    }

    protected function trigger(): void
    {
        app(DynaflowEngine::class)->trigger($this->model->getMorphClass(), 'update', $this->model, ['title' => 'x'], $this->user);
    }

    public function test_fires_when_nobody_is_assigned()
    {
        $this->trigger();

        Event::assertDispatched(StepAwaitingAssignee::class, fn ($e) => $e->step->is($this->step));
    }

    public function test_does_not_fire_when_someone_is_assigned()
    {
        $this->step->assignees()->create([
            'assignable_type' => $this->user->getMorphClass(),
            'assignable_id'   => $this->user->getKey(),
        ]);

        $this->trigger();

        Event::assertNotDispatched(StepAwaitingAssignee::class);
    }

    public function test_counts_assignees_stored_by_activation_hooks_and_live_resolvers()
    {
        app(DynaflowHookManager::class)->resolveAssigneesUsing(fn () => [$this->user]);

        $this->trigger();

        Event::assertNotDispatched(StepAwaitingAssignee::class);
    }
}
