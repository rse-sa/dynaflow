<?php

namespace RSE\DynaFlow\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use RSE\DynaFlow\Models\DynaflowInstance;
use RSE\DynaFlow\Models\DynaflowStep;

/**
 * Fired when a human step activates and nobody is assigned to it. The
 * instance stays pending on the step; listen to alert an admin, escalate,
 * or assign someone.
 */
class StepAwaitingAssignee
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public DynaflowInstance $instance,
        public DynaflowStep $step,
    ) {}
}
