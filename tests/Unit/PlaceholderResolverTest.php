<?php

namespace RSE\DynaFlow\Tests\Unit;

use RSE\DynaFlow\Models\DynaflowInstance;
use RSE\DynaFlow\Services\PlaceholderResolver;
use RSE\DynaFlow\Support\DynaflowContext;
use RSE\DynaFlow\Tests\TestCase;

class PlaceholderResolverTest extends TestCase
{
    protected function resolve(string $template, array $data): string
    {
        $ctx = new DynaflowContext(instance: new DynaflowInstance, targetStep: null, decision: 'approved', user: null, data: $data);

        return app(PlaceholderResolver::class)->resolve($template, $ctx);
    }

    public function test_context_reads_the_transition_context()
    {
        $this->assertSame('Reason: late', $this->resolve('Reason: {{context.reason}}', ['reason' => 'late']));
    }

    public function test_context_prefers_the_variables_key_when_present()
    {
        $this->assertSame('42', $this->resolve('{{context.total}}', ['variables' => ['total' => 42], 'total' => 1]));
    }

    public function test_unresolved_placeholder_is_left_untouched()
    {
        $this->assertSame('{{context.missing}}', $this->resolve('{{context.missing}}', []));
    }
}
