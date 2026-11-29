<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zenith_training_schedules', function (Blueprint $table): void {
            // Índices (desde 0) de las semanas de descarga del ciclo, como `weeks[i].deload` en la aplicación original.
            $table->jsonb('deload_weeks')->default('[]');
            // Solo en el plan pendiente: lunes desde el que sustituye al vigente.
            $table->date('effective_from')->nullable();
        });
        DB::statement('ALTER TABLE zenith_training_schedules DROP CONSTRAINT zenith_training_schedules_kind_check');
        DB::statement("ALTER TABLE zenith_training_schedules ADD CONSTRAINT zenith_training_schedules_kind_check CHECK (kind IN ('active', 'pending', 'template'))");
        DB::statement('ALTER TABLE zenith_training_schedules DROP CONSTRAINT zenith_training_schedules_shape_check');
        DB::statement("ALTER TABLE zenith_training_schedules ADD CONSTRAINT zenith_training_schedules_shape_check CHECK ((kind = 'active' AND start_date IS NOT NULL AND effective_from IS NULL) OR (kind = 'pending' AND start_date IS NOT NULL AND effective_from IS NOT NULL) OR (kind = 'template' AND name IS NOT NULL AND manual_active_week IS NULL AND effective_from IS NULL))");
        DB::statement("ALTER TABLE zenith_training_schedules ADD CONSTRAINT zenith_training_schedules_deload_check CHECK (jsonb_typeof(deload_weeks) = 'array')");
        DB::statement("CREATE UNIQUE INDEX zenith_training_schedules_one_pending_index ON zenith_training_schedules (user_id) WHERE kind = 'pending' AND deleted_at IS NULL");

        // Historial del plan: copia completa de cada versión desde el lunes en que entra en vigor.
        // Lo usan los logros de constancia para saber qué plan regía cada semana pasada.
        Schema::create('zenith_plan_versions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('effective_from');
            // weeks_count, start_date, manual_active_week, weeks (listas de 7 UUID o null) y deload_weeks.
            $table->jsonb('document');
            $table->timestampTz('created_at');

            $table->unique(['user_id', 'effective_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zenith_plan_versions');
        DB::statement('DROP INDEX IF EXISTS zenith_training_schedules_one_pending_index');
        DB::statement("DELETE FROM zenith_training_schedules WHERE kind = 'pending'");
        DB::statement('ALTER TABLE zenith_training_schedules DROP CONSTRAINT zenith_training_schedules_deload_check');
        DB::statement('ALTER TABLE zenith_training_schedules DROP CONSTRAINT zenith_training_schedules_shape_check');
        DB::statement("ALTER TABLE zenith_training_schedules ADD CONSTRAINT zenith_training_schedules_shape_check CHECK ((kind = 'active' AND start_date IS NOT NULL) OR (kind = 'template' AND name IS NOT NULL AND manual_active_week IS NULL))");
        DB::statement('ALTER TABLE zenith_training_schedules DROP CONSTRAINT zenith_training_schedules_kind_check');
        DB::statement("ALTER TABLE zenith_training_schedules ADD CONSTRAINT zenith_training_schedules_kind_check CHECK (kind IN ('active', 'template'))");
        Schema::table('zenith_training_schedules', function (Blueprint $table): void {
            $table->dropColumn(['deload_weeks', 'effective_from']);
        });
    }
};
