<?php

namespace RSE\DynaFlow\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RSE\DynaFlow\Concerns\HasRegisteredQueryScopes;
use RSE\DynaFlow\Database\Factories\DynaflowStepInstanceFactory;

/**
 * One row per (instance, step) "position" a workflow instance has been
 * placed at. See the creating migration's docblock for why this is
 * separate from `DynaflowStepExecution` (positions vs decisions).
 */
#[UseFactory(DynaflowStepInstanceFactory::class)]
class DynaflowStepInstance extends Model
{
    use HasFactory;
    use HasRegisteredQueryScopes;

    protected $fillable = [
        'dynaflow_instance_id',
        'dynaflow_step_id',
        'migrated_from_step_instance_id',
        'started_at',
        'closed_at',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'closed_at'  => 'datetime',
    ];

    public function instance(): BelongsTo
    {
        return $this->belongsTo(dynaflowInstanceModel(), 'dynaflow_instance_id');
    }

    public function step(): BelongsTo
    {
        return $this->belongsTo(DynaflowStep::class, 'dynaflow_step_id');
    }

    public function migratedFrom(): BelongsTo
    {
        return $this->belongsTo(static::class, 'migrated_from_step_instance_id');
    }

    public function wasMigratedInto(): bool
    {
        return $this->migrated_from_step_instance_id !== null;
    }
}
