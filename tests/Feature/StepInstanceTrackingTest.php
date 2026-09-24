<?php

namespace RSE\DynaFlow\Tests\Feature;

use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RSE\DynaFlow\Models\Dynaflow;
use RSE\DynaFlow\Models\DynaflowInstance;
use RSE\DynaFlow\Models\DynaflowStep;
use RSE\DynaFlow\Services\DynaflowEngine;
use RSE\DynaFlow\Tests\Models\TestModel;
use RSE\DynaFlow\Tests\Models\User;
use RSE\DynaFlow\Tests\TestCase;

class StepInstanceTrackingTest extends TestCase
{
    use RefreshDatabase;

    protected DynaflowEngine $engine;

    protected User $user;

    protected TestModel $model;

    protected Dynaflow $workflow;

    protected DynaflowStep $review;

    protected DynaflowStep $approve;

    protected DynaflowStep $done;

    protected function setUp(): void
    {
        parent::setUp();

        $this->engine = app(DynaflowEngine::class);
        $this->user   = User::factory()->create();
        $this->model  = TestModel::factory()->create();

        $this->workflow = Dynaflow::factory()->create([
            'topic'  => $this->model->getMorphClass(),
            'action' => 'update',
            'active' => true,
        ]);

        $this->review  = DynaflowStep::factory()->create(['dynaflow_id' => $this->workflow->id, 'key' => 'review', 'order' => 1]);
        $this->approve = DynaflowStep::factory()->create(['dynaflow_id' => $this->workflow->id, 'key' => 'approve', 'order' => 2]);
        $this->done    = DynaflowStep::factory()->create(['dynaflow_id' => $this->workflow->id, 'key' => 'done', 'order' => 3, 'is_final' => true]);

        $this->review->allowedTransitions()->attach($this->approve->id);
        $this->approve->allowedTransitions()->attach($this->done->id);

        foreach ([$this->review, $this->approve] as $step) {
            $step->assignees()->create([
                'assignable_type' => $this->user->getMorphClass(),
                'assignable_id'   => $this->user->getKey(),
            ]);
        }
    }

    protected function trigger(): DynaflowInstance
    {
        return $this->engine->trigger($this->model->getMorphClass(), 'update', $this->model, ['title' => 'x'], $this->user);
    }

    public function test_trigger_sets_started_dynaflow_and_opens_first_step()
    {
        $instance = $this->trigger();

        $this->assertSame($this->workflow->id, $instance->started_dynaflow_id);
        $this->assertSame($this->review->id, $instance->stepInstances()->whereNull('closed_at')->value('dynaflow_step_id'));
        $this->assertSame(1, $instance->stepInstances()->count());
    }

    public function test_transition_moves_the_open_row_and_completion_closes_it()
    {
        $instance = $this->trigger();

        $this->engine->transitionTo($instance, $this->approve, $this->user, 'approved');

        $open = $instance->stepInstances()->whereNull('closed_at')->get();
        $this->assertCount(1, $open);
        $this->assertSame($this->approve->id, $open->first()->dynaflow_step_id);

        $this->engine->transitionTo($instance->fresh(), $this->done, $this->user, 'approved');

        $this->assertSame(0, $instance->stepInstances()->whereNull('closed_at')->count());
        $this->assertSame(2, $instance->stepInstances()->count());
    }

    public function test_cancel_closes_the_open_row()
    {
        $instance = $this->trigger();

        $this->engine->cancelWorkflow($instance, $this->user, 'rejected');

        $this->assertSame(0, $instance->stepInstances()->whereNull('closed_at')->count());
    }

    public function test_superseded_duplicate_has_no_open_row()
    {
        $first = $this->trigger();
        $this->trigger();

        $this->assertSame(0, $first->stepInstances()->whereNull('closed_at')->count());
    }

    public function test_started_dynaflow_id_cannot_change_once_set()
    {
        $instance = $this->trigger();
        $other    = Dynaflow::factory()->create();

        $this->expectException(\RuntimeException::class);

        $instance->update(['started_dynaflow_id' => $other->id]);
    }

    public function test_advance_past_carried_step_moves_the_open_row()
    {
        $instance = $this->trigger();

        $this->engine->advancePastCarriedStep($instance, $this->review, $this->approve, $this->user);

        $open = $instance->stepInstances()->whereNull('closed_at')->get();
        $this->assertCount(1, $open);
        $this->assertSame($this->approve->id, $open->first()->dynaflow_step_id);
        $this->assertSame($this->approve->id, $instance->fresh()->current_step_id);
    }

    public function test_advance_past_carried_step_refuses_when_instance_is_elsewhere()
    {
        $instance = $this->trigger();

        $this->expectException(Exception::class);

        $this->engine->advancePastCarriedStep($instance, $this->approve, $this->done, $this->user);
    }
}
