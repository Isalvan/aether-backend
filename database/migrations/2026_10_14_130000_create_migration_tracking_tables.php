<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tablas comunes de seguimiento de importaciones desde sistemas anteriores. El importador de Flowt las
 * crea con la misma forma en su propia migración: por eso aquí y allí solo se crean si no existen, y al
 * fusionar los dos módulos da igual cuál se ejecute primero.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('migration_runs')) {
            // Ejecuciones de importación desde un sistema anterior. El resumen no lleva datos personales.
            Schema::create('migration_runs', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('source', 60);
                $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
                $table->string('status', 20)->default('running');
                $table->timestampTz('started_at');
                $table->timestampTz('completed_at')->nullable();
                $table->jsonb('summary')->nullable();

                $table->index(['user_id', 'source', 'started_at']);
            });
            DB::statement("ALTER TABLE migration_runs ADD CONSTRAINT migration_runs_status_check CHECK (status IN ('running', 'completed', 'failed', 'rolled_back'))");
        }

        if (! Schema::hasTable('migration_id_mappings')) {
            // Correspondencia entre identificadores del sistema anterior y filas de este backend. Es lo que hace
            // repetible la importación: la misma entidad de origen siempre acaba en la misma fila de destino.
            Schema::create('migration_id_mappings', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                // Última ejecución que creó o actualizó la correspondencia.
                $table->foreignUuid('migration_run_id')->nullable()->constrained('migration_runs')->nullOnDelete();
                $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
                $table->string('source', 60);
                $table->string('source_entity', 100);
                $table->string('source_id', 512);
                $table->string('target_table', 100);
                $table->uuid('target_id');
                $table->string('source_hash', 128)->nullable();
                $table->timestampsTz();

                $table->unique(['source', 'source_entity', 'source_id', 'user_id'], 'migration_id_mappings_source_unique');
                $table->index(['user_id', 'target_table', 'target_id']);
            });
        }
    }

    public function down(): void
    {
        // Las tablas son compartidas con el importador de Flowt: solo se eliminan si nadie más las usa.
        if (! Schema::hasTable('flowt_financial_accounts')) {
            Schema::dropIfExists('migration_id_mappings');
            Schema::dropIfExists('migration_runs');
        }
    }
};
