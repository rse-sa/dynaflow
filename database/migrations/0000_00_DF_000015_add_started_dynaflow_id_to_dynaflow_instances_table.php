<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The definition an instance originally started on. `dynaflow_id` can
     * move to a newer version; this column is set once and never changes
     * (enforced in `DynaflowInstance::booted()`, not in the DB).
     */
    public function up(): void
    {
        Schema::table('dynaflow_instances', function (Blueprint $table) {
            $table->foreignId('started_dynaflow_id')
                ->nullable()
                ->after('dynaflow_id')
                ->constrained('dynaflows')
                ->nullOnDelete();
        });

        // existing instances started on the definition they point at now
        DB::statement(<<<'SQL'
            UPDATE dynaflow_instances
            SET started_dynaflow_id = dynaflow_id
            WHERE started_dynaflow_id IS NULL
        SQL);
    }

    public function down(): void
    {
        Schema::table('dynaflow_instances', function (Blueprint $table) {
            $table->dropConstrainedForeignId('started_dynaflow_id');
        });
    }
};
