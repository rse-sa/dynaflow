<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Custom Models
    |--------------------------------------------------------------------------
    |
    | Extend the base models to add custom relationships or functionality.
    | Custom models must extend their base counterparts.
    |
    */
    'models' => [
        'instance' => \RSE\DynaFlow\Models\DynaflowInstance::class,
        'data' => \RSE\DynaFlow\Models\DynaflowData::class,
        'step_execution' => \RSE\DynaFlow\Models\DynaflowStepExecution::class,
        'parallel_execution' => \RSE\DynaFlow\Models\DynaflowParallelExecution::class,
        'step_assignee' => \RSE\DynaFlow\Models\DynaflowStepAssignee::class,
        'step_instance' => \RSE\DynaFlow\Models\DynaflowStepInstance::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Custom Step Types
    |--------------------------------------------------------------------------
    |
    | Extra step types on top of the built-in ones. Stateful types wait for a
    | human decision; stateless types auto-execute through the action handler
    | named by the step's `action_handler` (or its type).
    |
    | With `strict` on, saving a step whose type is in neither list throws.
    | Off by default: unknown types then behave like human (stateful) steps.
    |
    */
    'step_types' => [
        'strict'    => env('DYNAFLOW_STRICT_STEP_TYPES', false),
        'stateful'  => [],
        'stateless' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Debug Mode
    |--------------------------------------------------------------------------
    |
    | When enabled, Dynaflow writes detailed debug logs for all workflow
    | actions: triggers, step activations, transitions, completions, hook
    | invocations, and more. Useful for tracing unexpected behavior.
    |
    | Enable in .env: DYNAFLOW_DEBUG=true
    |
    */
    'debug' => env('DYNAFLOW_DEBUG', false),

    /*
    |--------------------------------------------------------------------------
    | Log Channel
    |--------------------------------------------------------------------------
    |
    | The Laravel log channel to write debug logs to. Leave null to use
    | the application's default log channel.
    |
    | Example: 'daily', 'stack', 'stderr'
    |
    */
    'log_channel' => env('DYNAFLOW_LOG_CHANNEL', null),
];
