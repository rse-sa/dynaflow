<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Set when an execution is a copy of an older decision carried onto a new
     * step by a cross-version instance migration. Points back at the original
     * row, which keeps its actor and `executed_at`. Filter
     * `carried_from_execution_id IS NULL` when counting real decisions.
     */
    public function up(): void
    {
        Schema::table('dynaflow_step_executions', function (Blueprint $table) {
            $table->foreignId('carried_from_execution_id')
                ->nullable()
                ->after('id')
                ->constrained('dynaflow_step_executions')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('dynaflow_step_executions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('carried_from_execution_id');
        });
    }
};
