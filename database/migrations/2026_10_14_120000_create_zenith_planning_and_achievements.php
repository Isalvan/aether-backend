<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Plan semanal vigente (uno por cuenta) y plantillas reutilizables: mismo modelo, distinto `kind`.
        Schema::create('zenith_training_schedules', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->string('kind', 20);
            $table->string('name', 160)->nullable();
            $table->smallInteger('weeks_count')->default(1);
            // Fecha desde la que se cuentan las semanas del ciclo. Solo en el plan vigente.
            $table->date('start_date')->nullable();
            // Si no es nulo, fija la semana activa en lugar de calcularla por fecha.
            $table->smallInteger('manual_active_week')->nullable();
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->index(['user_id', 'kind']);
        });
        DB::statement("ALTER TABLE zenith_training_schedules ADD CONSTRAINT zenith_training_schedules_kind_check CHECK (kind IN ('active', 'template'))");
        DB::statement('ALTER TABLE zenith_training_schedules ADD CONSTRAINT zenith_training_schedules_weeks_check CHECK (weeks_count BETWEEN 1 AND 12)');
        DB::statement('ALTER TABLE zenith_training_schedules ADD CONSTRAINT zenith_training_schedules_manual_week_check CHECK (manual_active_week IS NULL OR (manual_active_week >= 0 AND manual_active_week < weeks_count))');
        DB::statement("ALTER TABLE zenith_training_schedules ADD CONSTRAINT zenith_training_schedules_shape_check CHECK ((kind = 'active' AND start_date IS NOT NULL) OR (kind = 'template' AND name IS NOT NULL AND manual_active_week IS NULL))");
        DB::statement("CREATE UNIQUE INDEX zenith_training_schedules_one_active_index ON zenith_training_schedules (user_id) WHERE kind = 'active' AND deleted_at IS NULL");

        // Rutina asignada a cada día de cada semana del ciclo. Un día sin fila es un día de descanso.
        Schema::create('zenith_training_schedule_days', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('schedule_id')->constrained('zenith_training_schedules')->cascadeOnDelete();
            $table->smallInteger('week_index');
            // 0 domingo a 6 sábado, igual que en la aplicación original.
            $table->smallInteger('day_of_week');
            $table->foreignUuid('routine_id')->constrained('zenith_routines')->cascadeOnDelete();

            $table->unique(['schedule_id', 'week_index', 'day_of_week']);
            $table->index('routine_id');
        });
        DB::statement('ALTER TABLE zenith_training_schedule_days ADD CONSTRAINT zenith_training_schedule_days_range_check CHECK (week_index BETWEEN 0 AND 11 AND day_of_week BETWEEN 0 AND 6)');

        // Justificante de un día: reduce el objetivo de esa semana para la racha. Uno por día.
        Schema::create('zenith_streak_protections', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->date('protected_date');
            $table->string('reason', 20);
            $table->string('notes', 500)->nullable();
            $table->timestampsTz();

            $table->unique(['user_id', 'protected_date']);
        });
        DB::statement("ALTER TABLE zenith_streak_protections ADD CONSTRAINT zenith_streak_protections_reason_check CHECK (reason IN ('sick', 'vacation', 'personal', 'other'))");

        // Niveles de logro ya concedidos. El progreso se deriva del historial; esto solo guarda cuándo se alcanzó.
        Schema::create('zenith_achievements', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('achievement_code', 100);
            $table->smallInteger('level');
            $table->jsonb('context')->nullable();
            $table->timestampTz('achieved_at');

            $table->unique(['user_id', 'achievement_code', 'level']);
        });
        DB::statement('ALTER TABLE zenith_achievements ADD CONSTRAINT zenith_achievements_level_check CHECK (level >= 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('zenith_achievements');
        Schema::dropIfExists('zenith_streak_protections');
        Schema::dropIfExists('zenith_training_schedule_days');
        Schema::dropIfExists('zenith_training_schedules');
    }
};
