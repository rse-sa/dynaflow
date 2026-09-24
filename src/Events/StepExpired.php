<?php

namespace RSE\DynaFlow\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use RSE\DynaFlow\Models\DynaflowInstance;
use RSE\DynaFlow\Models\DynaflowStep;

/**
 * Fired when a step passes its `max_duration_to_reject` / `max_duration_to_accept`
 * limit, right before the timeout is handled. `$outcome` is 'reject' or 'accept'.
 */
class StepExpired
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public DynaflowInstance $instance,
        public DynaflowStep $step,
        public string $outcome,
    ) {}
}
