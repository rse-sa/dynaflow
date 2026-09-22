<?php

namespace RSE\DynaFlow\Services\Builders;

use Closure;
use RSE\DynaFlow\DynaflowHookManager;

/**
 * Builder for before transition hooks.
 */
class BeforeTransitionHookBuilder
{
    protected DynaflowHookManager $manager;

    protected string|array $stepIdentifier;

    protected ?string $topic;

    protected ?string $action;

    public function __construct(
        DynaflowHookManager $manager,
        string|array $stepIdentifier,
        ?string $topic = null,
        ?string $action = null
    ) {
        $this->manager        = $manager;
        $this->stepIdentifier = $stepIdentifier;
        $this->topic          = $topic;
        $this->action         = $action;
    }

    /**
     * Register the before transition hook.
     *
     * @param  Closure  $callback  The callback to execute
     */
    public function execute(Closure $callback): void
    {
        $this->manager->pushBeforeTransitionToHook($this->stepIdentifier, $callback, $this->topic, $this->action);
    }
}
