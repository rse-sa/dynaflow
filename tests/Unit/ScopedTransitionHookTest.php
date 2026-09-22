<?php

namespace RSE\DynaFlow\Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use RSE\DynaFlow\DynaflowHookManager;
use RSE\DynaFlow\Models\Dynaflow;
use RSE\DynaFlow\Models\DynaflowInstance;
use RSE\DynaFlow\Models\DynaflowStep;
use RSE\DynaFlow\Support\DynaflowContext;
use RSE\DynaFlow\Tests\Models\User;
use RSE\DynaFlow\Tests\TestCase;

class ScopedTransitionHookTest extends TestCase
{
    use RefreshDatabase;

    protected DynaflowHookManager $hookManager;

    protected array $fired = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->hookManager = new DynaflowHookManager;
    }

    protected function reviewToApproval(string $topic, string $action = 'create'): DynaflowContext
    {
        $workflow = Dynaflow::factory()->create(['topic' => $topic, 'action' => $action]);
        $review   = DynaflowStep::factory()->create(['dynaflow_id' => $workflow->id, 'key' => 'review']);
        $approval = DynaflowStep::factory()->create(['dynaflow_id' => $workflow->id, 'key' => 'approval']);

        return new DynaflowContext(
            instance: DynaflowInstance::factory()->create(['dynaflow_id' => $workflow->id]),
            targetStep: $approval,
            decision: 'approved',
            user: User::factory()->create(),
            sourceStep: $review,
        );
    }

    protected function recorder(string $name): \Closure
    {
        return function () use ($name) {
            $this->fired[] = $name;
        };
    }

    public function test_scoped_transition_hook_does_not_fire_for_another_topic_with_the_same_action_and_steps()
    {
        $this->hookManager->forWorkflow('contract', 'create')
            ->whenTransitioning()
            ->between('review', 'approval')
            ->execute($this->recorder('contract'));

        $this->hookManager->runTransitionHooks($this->reviewToApproval('invoice'));

        $this->assertSame([], $this->fired);
    }

    public function test_scoped_transition_hook_fires_for_its_own_workflow()
    {
        $this->hookManager->forWorkflow('contract', 'create')
            ->whenTransitioning()
            ->between('review', 'approval')
            ->execute($this->recorder('contract'));

        $this->hookManager->runTransitionHooks($this->reviewToApproval('contract'));

        $this->assertSame(['contract'], $this->fired);
    }

    public function test_scoped_transition_hook_with_wildcard_action_fires_for_any_action_of_its_topic()
    {
        $this->hookManager->forWorkflow('contract', '*')
            ->whenTransitioning()
            ->between('review', 'approval')
            ->execute($this->recorder('contract'));

        $this->hookManager->runTransitionHooks($this->reviewToApproval('contract', 'renew'));
        $this->hookManager->runTransitionHooks($this->reviewToApproval('invoice', 'renew'));

        $this->assertSame(['contract'], $this->fired);
    }

    public function test_scoped_transition_hook_with_wildcard_target_fires()
    {
        $this->hookManager->forWorkflow('contract', 'create')
            ->whenTransitioning()
            ->between('review')
            ->execute($this->recorder('contract'));

        $this->hookManager->runTransitionHooks($this->reviewToApproval('contract'));

        $this->assertSame(['contract'], $this->fired);
    }

    public function test_global_transition_hooks_fire_for_every_workflow()
    {
        $this->hookManager->builder()->whenTransitioning()->between('review', 'approval')->execute($this->recorder('keys'));
        $this->hookManager->builder()->whenTransitioning()->between('*', '*')->execute($this->recorder('wildcards'));
        $this->hookManager->onTransition('create:review', 'create:approval', $this->recorder('long keys'));

        $this->hookManager->runTransitionHooks($this->reviewToApproval('contract'));
        $this->hookManager->runTransitionHooks($this->reviewToApproval('invoice'));

        $this->assertEqualsCanonicalizing(
            ['keys', 'wildcards', 'long keys', 'keys', 'wildcards', 'long keys'],
            $this->fired,
        );
    }

    public function test_scoped_transition_hook_can_block_the_transition()
    {
        $this->hookManager->forWorkflow('contract', 'create')
            ->whenTransitioning()
            ->between('review', 'approval')
            ->execute(fn () => false);

        $this->assertFalse($this->hookManager->runTransitionHooks($this->reviewToApproval('contract')));
        $this->assertTrue($this->hookManager->runTransitionHooks($this->reviewToApproval('invoice')));
    }

    public function test_scoped_before_and_after_transition_to_hooks_do_not_fire_for_another_topic()
    {
        $this->hookManager->forWorkflow('contract', 'create')->beforeTransitionTo('approval')->execute($this->recorder('before'));
        $this->hookManager->forWorkflow('contract', 'create')->afterTransitionTo('approval')->execute($this->recorder('after'));

        $invoice = $this->reviewToApproval('invoice');
        $this->hookManager->runBeforeTransitionToHooks($invoice);
        $this->hookManager->runAfterTransitionToHooks($invoice);

        $this->assertSame([], $this->fired);

        $contract = $this->reviewToApproval('contract');
        $this->hookManager->runBeforeTransitionToHooks($contract);
        $this->hookManager->runAfterTransitionToHooks($contract);

        $this->assertSame(['before', 'after'], $this->fired);
    }

    public function test_scoped_before_transition_to_hook_with_wildcard_step_fires_for_its_topic_only()
    {
        $this->hookManager->forWorkflow('contract', '*')->beforeTransitionTo('*')->execute($this->recorder('before'));

        $this->hookManager->runBeforeTransitionToHooks($this->reviewToApproval('contract'));
        $this->hookManager->runBeforeTransitionToHooks($this->reviewToApproval('invoice'));

        $this->assertSame(['before'], $this->fired);
    }
}
