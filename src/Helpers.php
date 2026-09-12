<?php

use RSE\DynaFlow\Models\DynaflowData;
use RSE\DynaFlow\Models\DynaflowInstance;
use RSE\DynaFlow\Models\DynaflowParallelExecution;
use RSE\DynaFlow\Models\DynaflowStepAssignee;
use RSE\DynaFlow\Models\DynaflowStepExecution;

if (! function_exists('dynaflowInstanceModel')) {
    /**
     * Get the configured DynaflowInstance model class.
     *
     * @return class-string<DynaflowInstance>
     */
    function dynaflowInstanceModel(): string
    {
        return config('dynaflow.models.instance', DynaflowInstance::class);
    }
}

if (! function_exists('dynaflowDataModel')) {
    /**
     * Get the configured DynaflowData model class.
     *
     * @return class-string<DynaflowData>
     */
    function dynaflowDataModel(): string
    {
        return config('dynaflow.models.data', DynaflowData::class);
    }
}

if (! function_exists('dynaflowStepExecutionModel')) {
    /**
     * Get the configured DynaflowStepExecution model class.
     *
     * @return class-string<DynaflowStepExecution>
     */
    function dynaflowStepExecutionModel(): string
    {
        return config('dynaflow.models.step_execution', DynaflowStepExecution::class);
    }
}

if (! function_exists('dynaflowParallelExecutionModel')) {
    /**
     * Get the configured DynaflowParallelExecution model class.
     *
     * @return class-string<DynaflowParallelExecution>
     */
    function dynaflowParallelExecutionModel(): string
    {
        return config('dynaflow.models.parallel_execution', DynaflowParallelExecution::class);
    }
}

if (! function_exists('dynaflowStepAssigneeModel')) {
    /**
     * Get the configured DynaflowStepAssignee model class.
     *
     * @return class-string<DynaflowStepAssignee>
     */
    function dynaflowStepAssigneeModel(): string
    {
        return config('dynaflow.models.step_assignee', DynaflowStepAssignee::class);
    }
}
