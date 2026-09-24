<?php

namespace RSE\DynaFlow\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use RSE\DynaFlow\Concerns\HasRegisteredQueryScopes;
use RSE\DynaFlow\Database\Factories\DynaflowStepExecutionFactory;

#[UseFactory(DynaflowStepExecutionFactory::class)]
class DynaflowStepExecution extends Model
{
    use HasFactory;
    use HasRegisteredQueryScopes;

    /**
     * Decision for the execution that closes a step whose work was moved to
     * another step by a cross-version instance migration.
     */
    public const DECISION_MIGRATED = 'migrated';

    protected $fillable = [
        'dynaflow_instance_id',
        'dynaflow_step_id',
        'carried_from_execution_id',
        'executed_by_type',
        'executed_by_id',
        'decision',
        'bypassed',
        'note',
        'duration',
        'execution_started_at',
        'executed_at',
    ];

    protected $casts = [
        'bypassed'             => 'boolean',
        'execution_started_at' => 'datetime',
        'executed_at'          => 'datetime',
    ];

    public function instance(): BelongsTo
    {
        return $this->belongsTo(dynaflowInstanceModel(), 'dynaflow_instance_id');
    }

    public function step(): BelongsTo
    {
        return $this->belongsTo(DynaflowStep::class, 'dynaflow_step_id');
    }

    public function executedBy(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * The original human act this row was carried forward from, if any.
     */
    public function carriedFrom(): BelongsTo
    {
        return $this->belongsTo(dynaflowStepExecutionModel(), 'carried_from_execution_id');
    }

    /**
     * True for a copy of an older decision carried onto a new step, not a
     * fresh act. Exclude these when counting real decisions.
     */
    public function isCarried(): bool
    {
        return $this->carried_from_execution_id !== null;
    }
}
