<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per step an instance has been placed on (positions), unlike
     * `dynaflow_step_executions` which records decisions. A step can be
     * occupied with no decisions yet. Rows are kept in sync by the
     * `TracksStepInstances` trait on `DynaflowInstance`.
     * `migrated_from_step_instance_id` links a row to the one it replaced
     * during a cross-version instance migration.
     */
    public function up(): void
    {
        Schema::create('dynaflow_step_instances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dynaflow_instance_id')->constrained()->cascadeOnDelete();
            $table->foreignId('dynaflow_step_id')->constrained()->cascadeOnDelete();
            $table->foreignId('migrated_from_step_instance_id')
                ->nullable()
                ->constrained('dynaflow_step_instances')
                ->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['dynaflow_instance_id', 'dynaflow_step_id'], 'dynaflow_step_instances_instance_step_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dynaflow_step_instances');
    }
};
