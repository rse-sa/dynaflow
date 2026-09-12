<?php

namespace RSE\DynaFlow\Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use RSE\DynaFlow\Actions\DecisionActionHandler;
use RSE\DynaFlow\Actions\JoinActionHandler;
use RSE\DynaFlow\Actions\ParallelActionHandler;
use RSE\DynaFlow\Actions\ScriptActionHandler;
use RSE\DynaFlow\Actions\SubWorkflowActionHandler;
use RSE\DynaFlow\Models\Dynaflow;
use RSE\DynaFlow\Models\DynaflowStep;
use RSE\DynaFlow\Tests\TestCase;

/**
 * CORE-161 tripwire — every built-in action handler that reads its FULL
 * action_config array must go through the new keyless getActionConfigs()
 * accessor, not the keyed getActionConfig(string $key, mixed $default = null)
 * (which raises ArgumentCountError when called with no args).
 *
 * Before this fix, `getActionConfig()` in `execute()` threw unconditionally,
 * making the parallel/join/decision/script/sub-workflow step types entirely
 * unusable.
 */
class ActionHandlersConfigAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_getActionConfigs_returns_full_config_array(): void
    {
        $dynaflow = Dynaflow::factory()->create();

        $step = DynaflowStep::create([
            'dynaflow_id'   => $dynaflow->id,
            'name'          => ['en' => 'Fork'],
            'order'         => 1,
            'action_config' => ['branches' => ['a', 'b'], 'wait_for_all' => true],
        ]);

        $this->assertSame(
            ['branches' => ['a', 'b'], 'wait_for_all' => true],
            $step->getActionConfigs()
        );
    }

    public function test_getActionConfigs_returns_empty_array_when_null(): void
    {
        $dynaflow = Dynaflow::factory()->create();

        $step = DynaflowStep::create([
            'dynaflow_id' => $dynaflow->id,
            'name'        => ['en' => 'Empty'],
            'order'       => 1,
        ]);

        $this->assertSame([], $step->getActionConfigs());
    }

    /**
     * Every built-in action handler that pulls the FULL config in `execute()`
     * must use the new keyless `getActionConfigs()` accessor. Regression to a
     * zero-arg `getActionConfig()` call raises `ArgumentCountError` — grep
     * covers that mechanically here to catch it at test time.
     */
    public function test_no_handler_uses_zero_arg_getActionConfig(): void
    {
        $handlers = [
            ParallelActionHandler::class,
            JoinActionHandler::class,
            DecisionActionHandler::class,
            ScriptActionHandler::class,
            SubWorkflowActionHandler::class,
        ];

        foreach ($handlers as $handlerClass) {
            $sourcePath = (new \ReflectionClass($handlerClass))->getFileName();
            $source     = file_get_contents($sourcePath);

            $this->assertStringNotContainsString(
                '$step->getActionConfig()',
                $source,
                $handlerClass . " must not call getActionConfig() with no arguments — use getActionConfigs() when the whole config array is needed."
            );
        }
    }
}
