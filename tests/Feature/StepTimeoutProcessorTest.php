<?php

namespace RSE\DynaFlow\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use RSE\DynaFlow\Events\StepExpired;
use RSE\DynaFlow\Models\Dynaflow;
use RSE\DynaFlow\Models\DynaflowInstance;
use RSE\DynaFlow\Models\DynaflowStep;
use RSE\DynaFlow\Services\StepTimeoutProcessor;
use RSE\DynaFlow\Tests\Models\TestModel;
use RSE\DynaFlow\Tests\Models\User;
use RSE\DynaFlow\Tests\TestCase;

class StepTimeoutProcessorTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Dynaflow $workflow;

    protected DynaflowStep $review;

    protected DynaflowStep $next;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user     = User::factory()->create();
        $this->workflow = Dynaflow::factory()->create(['topic' => TestModel::class, 'action' => 'update']);
        $this->review   = DynaflowStep::factory()->create(['dynaflow_id' => $this->workflow->id, 'key' => 'review', 'order' => 1]);
        $this->next     = DynaflowStep::factory()->create(['dynaflow_id' => $this->workflow->id, 'key' => 'next', 'order' => 2]);

        $this->review->allowedTransitions()->attach($this->next->id);
    }

    protected function tearDown(): void
    {
        StepTimeoutProcessor::resolveActorUsing(null);
        StepTimeoutProcessor::handleUsing(null);

        parent::tearDown();
    }

    protected function instanceOnReview(int $hoursAgo): DynaflowInstance
    {
        return DynaflowInstance::factory()->create([
            'dynaflow_id'       => $this->workflow->id,
            'status'            => 'pending',
            'current_step_id'   => $this->review->id,
            'step_started_at'   => now()->subHours($hoursAgo),
            'triggered_by_type' => $this->user->getMorphClass(),
            'triggered_by_id'   => $this->user->getKey(),
        ]);
    }

    protected function limit(array $metadata): void
    {
        $this->review->update(['metadata' => $metadata]);
    }

    public function test_rejects_after_the_reject_limit()
    {
        $this->limit(['max_duration_to_reject' => 24]);
        $instance = $this->instanceOnReview(25);

        $this->artisan('dynaflow:process-expired-steps')->assertSuccessful();

        $this->assertSame('auto_rejected', $instance->fresh()->status);
    }

    public function test_accepts_to_the_only_transition_without_assignee_authorization()
    {
        $this->limit(['max_duration_to_accept' => 2]);
        $instance = $this->instanceOnReview(3);

        $stats = app(StepTimeoutProcessor::class)->process();

        $this->assertSame(1, $stats['accepted']);
        $this->assertSame($this->next->id, $instance->fresh()->current_step_id);
        $this->assertDatabaseHas('dynaflow_step_executions', [
            'dynaflow_instance_id' => $instance->id,
            'dynaflow_step_id'     => $this->review->id,
            'decision'             => 'auto_approved',
        ]);
    }

    public function test_leaves_steps_that_are_not_expired_yet()
    {
        $this->limit(['max_duration_to_reject' => 24]);
        $instance = $this->instanceOnReview(5);

        $stats = app(StepTimeoutProcessor::class)->process();

        $this->assertSame(0, $stats['expired']);
        $this->assertSame('pending', $instance->fresh()->status);
    }

    public function test_dry_run_changes_nothing()
    {
        $this->limit(['max_duration_to_reject' => 1]);
        $instance = $this->instanceOnReview(2);

        $stats = app(StepTimeoutProcessor::class)->process(dryRun: true);

        $this->assertSame(1, $stats['expired']);
        $this->assertSame('pending', $instance->fresh()->status);
    }

    public function test_running_twice_only_handles_once()
    {
        $this->limit(['max_duration_to_reject' => 1]);
        $this->instanceOnReview(2);

        app(StepTimeoutProcessor::class)->process();
        $second = app(StepTimeoutProcessor::class)->process();

        $this->assertSame(0, $second['expired']);
    }

    public function test_ambiguous_accept_route_is_skipped()
    {
        $other = DynaflowStep::factory()->create(['dynaflow_id' => $this->workflow->id, 'key' => 'other', 'order' => 3]);
        $this->review->allowedTransitions()->attach($other->id);
        $this->limit(['max_duration_to_accept' => 1]);
        $instance = $this->instanceOnReview(2);

        $stats = app(StepTimeoutProcessor::class)->process();

        $this->assertSame(1, $stats['skipped']);
        $this->assertSame($this->review->id, $instance->fresh()->current_step_id);
    }

    public function test_timeout_route_picks_the_target()
    {
        $other = DynaflowStep::factory()->create(['dynaflow_id' => $this->workflow->id, 'key' => 'other', 'order' => 3]);
        $this->review->allowedTransitions()->attach($other->id);
        $this->limit(['max_duration_to_accept' => 1, 'timeout_route' => 'other']);
        $instance = $this->instanceOnReview(2);

        app(StepTimeoutProcessor::class)->process();

        $this->assertSame($other->id, $instance->fresh()->current_step_id);
    }

    public function test_custom_actor_and_handler_and_event()
    {
        Event::fake([StepExpired::class]);

        $system = User::factory()->create();
        StepTimeoutProcessor::resolveActorUsing(fn () => $system);

        $this->limit(['max_duration_to_reject' => 1]);
        $instance = $this->instanceOnReview(2);

        app(StepTimeoutProcessor::class)->process();

        Event::assertDispatched(StepExpired::class, fn ($e) => $e->outcome === 'reject');
        $this->assertDatabaseHas('dynaflow_step_executions', [
            'dynaflow_instance_id' => $instance->id,
            'executed_by_id'       => $system->getKey(),
        ]);

        $handled = [];
        StepTimeoutProcessor::handleUsing(function ($instance, $step, $outcome) use (&$handled) {
            $handled[] = $outcome;
        });

        $this->instanceOnReview(2);
        app(StepTimeoutProcessor::class)->process();

        $this->assertSame(['reject'], $handled);
    }
}
