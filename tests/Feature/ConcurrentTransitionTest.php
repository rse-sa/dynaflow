<?php

namespace RSE\DynaFlow\Tests\Feature;

use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RSE\DynaFlow\DynaflowHookManager;
use RSE\DynaFlow\Models\Dynaflow;
use RSE\DynaFlow\Models\DynaflowInstance;
use RSE\DynaFlow\Models\DynaflowStep;
use RSE\DynaFlow\Models\DynaflowStepExecution;
use RSE\DynaFlow\Services\DynaflowEngine;
use RSE\DynaFlow\Tests\Models\TestModel;
use RSE\DynaFlow\Tests\Models\User;
use RSE\DynaFlow\Tests\TestCase;

/**
 * Two requests acting on the same instance (double click, two approvers) each
 * hold their own copy of the model. The second one must see the state the first
 * one left in the database, not its own stale copy.
 */
class ConcurrentTransitionTest extends TestCase
{
    use RefreshDatabase;

    protected DynaflowEngine $engine;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->engine = app(DynaflowEngine::class);
        $this->user   = User::factory()->create();
    }

    public function test_a_stale_copy_cannot_complete_the_workflow_twice(): void
    {
        [$instance, $finalStep] = $this->pendingInstance();

        $completed = 0;
        app(DynaflowHookManager::class)->onComplete(TestModel::class, 'update', function () use (&$completed) {
            $completed++;
        });

        $staleCopy = DynaflowInstance::find($instance->id);

        $this->engine->transitionTo($instance, $finalStep, $this->user, 'approved');

        $this->assertThrows(
            fn () => $this->engine->transitionTo($staleCopy, $finalStep, $this->user, 'approved'),
            Exception::class,
            'Dynaflow instance is not pending',
        );

        $this->assertSame(1, $completed);
        $this->assertSame(1, DynaflowStepExecution::where('dynaflow_instance_id', $instance->id)->count());
    }

    public function test_a_stale_copy_cannot_cancel_a_completed_workflow(): void
    {
        [$instance, $finalStep] = $this->pendingInstance();

        $cancelled = 0;
        app(DynaflowHookManager::class)->onCancel(TestModel::class, 'update', function () use (&$cancelled) {
            $cancelled++;
        });

        $staleCopy = DynaflowInstance::find($instance->id);

        $this->engine->transitionTo($instance, $finalStep, $this->user, 'approved');

        $this->assertThrows(
            fn () => $this->engine->cancelWorkflow($staleCopy, $this->user, 'rejected'),
            Exception::class,
            'Dynaflow instance is not pending',
        );

        $this->assertSame(0, $cancelled);
        $this->assertSame('completed', $instance->fresh()->status);
    }

    public function test_a_stale_copy_cannot_act_on_a_step_the_instance_already_left(): void
    {
        [$instance, $middleStep] = $this->pendingInstance(finalSecondStep: false);

        $staleCopy = DynaflowInstance::find($instance->id);

        $this->engine->transitionTo($instance, $middleStep, $this->user, 'approved');

        $this->assertThrows(
            fn () => $this->engine->transitionTo($staleCopy, $middleStep, $this->user, 'approved'),
            Exception::class,
            'Dynaflow instance has moved to another step',
        );

        $this->assertSame(1, DynaflowStepExecution::where('dynaflow_instance_id', $instance->id)->count());
        $this->assertSame($middleStep->id, $instance->fresh()->current_step_id);
    }

    /**
     * @return array{0: DynaflowInstance, 1: DynaflowStep}
     */
    protected function pendingInstance(bool $finalSecondStep = true): array
    {
        $model = TestModel::factory()->create();

        $dynaflow = Dynaflow::factory()->create([
            'topic'  => $model->getMorphClass(),
            'action' => 'update',
        ]);

        $firstStep  = DynaflowStep::factory()->create(['dynaflow_id' => $dynaflow->id, 'order' => 1]);
        $secondStep = DynaflowStep::factory()->create([
            'dynaflow_id'     => $dynaflow->id,
            'order'           => 2,
            'is_final'        => $finalSecondStep,
            'workflow_status' => $finalSecondStep ? 'completed' : null,
        ]);

        $firstStep->allowedTransitions()->attach($secondStep->id);

        foreach ([$firstStep, $secondStep] as $step) {
            $step->assignees()->create([
                'assignable_type' => $this->user->getMorphClass(),
                'assignable_id'   => $this->user->getKey(),
            ]);
        }

        $instance = DynaflowInstance::factory()->create([
            'dynaflow_id'       => $dynaflow->id,
            'model_type'        => $model->getMorphClass(),
            'model_id'          => $model->getKey(),
            'current_step_id'   => $firstStep->id,
            'triggered_by_type' => $this->user->getMorphClass(),
            'triggered_by_id'   => $this->user->getKey(),
        ]);

        return [$instance, $secondStep];
    }
}
