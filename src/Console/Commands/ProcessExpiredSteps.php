<?php

namespace RSE\DynaFlow\Console\Commands;

use Illuminate\Console\Command;
use RSE\DynaFlow\Models\DynaflowInstance;
use RSE\DynaFlow\Models\DynaflowStep;
use RSE\DynaFlow\Services\StepTimeoutProcessor;

class ProcessExpiredSteps extends Command
{
    protected $signature = 'dynaflow:process-expired-steps
                            {--dry-run : List expired steps without changing anything}';

    protected $description = 'Auto-reject or auto-accept workflow steps that exceeded their maximum duration';

    public function handle(StepTimeoutProcessor $processor): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $stats = $processor->process($dryRun, function (DynaflowInstance $instance, DynaflowStep $step, string $outcome) {
            $this->line(sprintf('Instance #%s on step [%s]: %s', $instance->getKey(), $step->key, $outcome));
        });

        $this->table(['Expired', 'Rejected', 'Accepted', 'Skipped'], [array_values($stats)]);

        if ($dryRun && $stats['expired'] > 0) {
            $this->info('Dry run: nothing was changed.');
        }

        return self::SUCCESS;
    }
}
