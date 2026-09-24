<?php

namespace RSE\DynaFlow\Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use RSE\DynaFlow\Models\DynaflowStep;
use RSE\DynaFlow\Tests\TestCase;

class DynaflowStepTypeTest extends TestCase
{
    use RefreshDatabase;

    public function test_unknown_type_is_rejected_in_strict_mode()
    {
        config(['dynaflow.step_types.strict' => true]);

        $this->expectException(InvalidArgumentException::class);

        DynaflowStep::factory()->create(['type' => 'waiting_room']);
    }

    public function test_unknown_type_is_allowed_by_default()
    {
        $step = DynaflowStep::factory()->create(['type' => 'custom_plugin_step']);

        $this->assertFalse($step->isAutoExecutable());
    }

    public function test_delay_and_timer_are_stateless_and_use_the_delay_handler()
    {
        foreach (['delay', 'timer'] as $type) {
            $step = DynaflowStep::factory()->create(['type' => $type]);

            $this->assertTrue($step->isAutoExecutable());
            $this->assertSame('delay', $step->getActionHandler());
        }
    }

    public function test_custom_types_come_from_config()
    {
        config(['dynaflow.step_types.strict' => true, 'dynaflow.step_types.stateful' => ['sign_off']]);

        $step = DynaflowStep::factory()->create(['type' => 'sign_off']);

        $this->assertTrue($step->isStateful());
    }
}
