<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Cuenta de origen de una operación (el banco). No sustituye a las carteras ni guarda números completos.
        Schema::create('flowt_financial_accounts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->string('name', 120);
            $table->string('institution', 120)->nullable();
            $table->string('masked_identifier', 40)->nullable();
            $table->char('currency', 3);
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
            $table->softDeletesTz();
        });
        DB::statement("ALTER TABLE flowt_financial_accounts ADD CONSTRAINT flowt_financial_accounts_currency_check CHECK (currency ~ '^[A-Z]{3}$')");
        DB::statement('CREATE UNIQUE INDEX flowt_financial_accounts_name_index ON flowt_financial_accounts (user_id, lower(name)) WHERE deleted_at IS NULL');

        Schema::table('flowt_transactions', function (Blueprint $table): void {
            $table->foreignUuid('financial_account_id')->nullable()->constrained('flowt_financial_accounts')->restrictOnDelete();
            // Concepto tal como llegó del banco, antes de que el usuario lo editara.
            $table->string('original_concept', 500)->nullable();
            $table->index('financial_account_id');
        });

        // Tablas comunes con el importador de Zenith, que las crea con la misma forma en su propia migración:
        // solo se crean si no existen, para que al fusionar los dos módulos dé igual cuál se ejecute primero.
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
        Schema::dropIfExists('migration_id_mappings');
        Schema::dropIfExists('migration_runs');
        Schema::table('flowt_transactions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('financial_account_id');
            $table->dropColumn('original_concept');
        });
        Schema::dropIfExists('flowt_financial_accounts');
    }
};
