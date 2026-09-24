<?php

namespace RSE\DynaFlow\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use RSE\DynaFlow\Models\DynaflowInstance;
use RSE\DynaFlow\Models\DynaflowStep;

class DynaflowStepInstanceFactory extends Factory
{
    protected $model;

    public function __construct(...$arguments)
    {
        $this->model = dynaflowStepInstanceModel();
        parent::__construct(...$arguments);
    }

    public function definition(): array
    {
        return [
            'dynaflow_instance_id'            => DynaflowInstance::factory(),
            'dynaflow_step_id'                => DynaflowStep::factory(),
            'migrated_from_step_instance_id'  => null,
            'started_at'                      => now(),
            'closed_at'                       => null,
        ];
    }

    public function migratedFrom(int $stepInstanceId): self
    {
        return $this->state(fn () => [
            'migrated_from_step_instance_id' => $stepInstanceId,
        ]);
    }
}
