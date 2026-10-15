<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ajustes y perfil de entrenamiento. Tema, idioma y zona horaria viven en user_preferences de Platform.
        Schema::create('zenith_user_settings', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->primary()->constrained('users')->cascadeOnDelete();
            // Unidad en la que el usuario quiere ver los pesos. Los datos se guardan siempre en kilogramos.
            $table->string('weight_unit', 10)->default('kg');
            $table->string('distance_unit', 10)->default('km');
            $table->smallInteger('weekly_workout_goal')->default(4);
            $table->decimal('height_cm', 5, 1)->nullable();
            $table->date('birth_date')->nullable();
            $table->decimal('target_weight_kg', 6, 2)->nullable();
            $table->string('goal', 200)->nullable();
            $table->text('injuries')->nullable();
            $table->text('description')->nullable();
            $table->string('effort_scale', 20)->default('rpe');
            $table->boolean('internal_reminders_enabled')->default(false);
            $table->time('reminder_time')->nullable();
            $table->timestampsTz();
        });
        // Días de la semana, 0 domingo a 6 sábado, igual que en la aplicación original.
        DB::statement('ALTER TABLE zenith_user_settings ADD COLUMN available_days smallint[] NULL, ADD COLUMN reminder_days smallint[] NULL');
        DB::statement("ALTER TABLE zenith_user_settings ADD CONSTRAINT zenith_user_settings_weight_unit_check CHECK (weight_unit IN ('kg', 'lb'))");
        DB::statement("ALTER TABLE zenith_user_settings ADD CONSTRAINT zenith_user_settings_distance_unit_check CHECK (distance_unit IN ('km', 'mi'))");
        DB::statement('ALTER TABLE zenith_user_settings ADD CONSTRAINT zenith_user_settings_goal_check CHECK (weekly_workout_goal BETWEEN 1 AND 7)');
        DB::statement("ALTER TABLE zenith_user_settings ADD CONSTRAINT zenith_user_settings_effort_scale_check CHECK (effort_scale IN ('rpe', 'rir'))");
        DB::statement('ALTER TABLE zenith_user_settings ADD CONSTRAINT zenith_user_settings_height_check CHECK (height_cm IS NULL OR (height_cm > 0 AND height_cm <= 300))');
        DB::statement('ALTER TABLE zenith_user_settings ADD CONSTRAINT zenith_user_settings_target_weight_check CHECK (target_weight_kg IS NULL OR (target_weight_kg > 0 AND target_weight_kg <= 1000))');
        DB::statement('ALTER TABLE zenith_user_settings ADD CONSTRAINT zenith_user_settings_available_days_check CHECK (available_days IS NULL OR available_days <@ ARRAY[0,1,2,3,4,5,6]::smallint[])');
        DB::statement('ALTER TABLE zenith_user_settings ADD CONSTRAINT zenith_user_settings_reminder_days_check CHECK (reminder_days IS NULL OR reminder_days <@ ARRAY[0,1,2,3,4,5,6]::smallint[])');

        // Catálogo: ejercicios del sistema (sin propietario) y ejercicios propios de cada cuenta.
        Schema::create('zenith_exercises', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('owner_user_id')->nullable()->constrained('users')->restrictOnDelete();
            // Identificador estable de un ejercicio del sistema (por ejemplo "bench-press"). Nulo en los propios.
            $table->string('system_key', 80)->nullable();
            $table->string('name', 160);
            $table->string('normalized_name', 160);
            $table->string('muscle_code', 50);
            $table->string('equipment_code', 50);
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->index(['owner_user_id', 'is_active', 'normalized_name']);
            $table->index(['muscle_code', 'equipment_code', 'normalized_name']);
        });
        DB::statement("ALTER TABLE zenith_exercises ADD CONSTRAINT zenith_exercises_muscle_check CHECK (muscle_code IN ('chest', 'back', 'legs', 'shoulders', 'arms', 'core', 'other'))");
        DB::statement("ALTER TABLE zenith_exercises ADD CONSTRAINT zenith_exercises_equipment_check CHECK (equipment_code IN ('barbell', 'dumbbell', 'cable', 'machine', 'bodyweight', 'other'))");
        DB::statement('ALTER TABLE zenith_exercises ADD CONSTRAINT zenith_exercises_system_key_check CHECK ((owner_user_id IS NULL) = (system_key IS NOT NULL))');
        DB::statement('CREATE UNIQUE INDEX zenith_exercises_system_key_index ON zenith_exercises (system_key) WHERE system_key IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX zenith_exercises_system_unique_index ON zenith_exercises (normalized_name, muscle_code, equipment_code) WHERE owner_user_id IS NULL AND deleted_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX zenith_exercises_owner_unique_index ON zenith_exercises (owner_user_id, normalized_name, muscle_code, equipment_code) WHERE owner_user_id IS NOT NULL AND deleted_at IS NULL');

        Schema::create('zenith_routines', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->string('name', 160);
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            // Control de concurrencia optimista: cada guardado de la rutina completa lo incrementa.
            $table->integer('version')->default(1);
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->index(['user_id', 'is_active', 'name']);
        });

        // Hueco ordenado de una rutina: un ejercicio principal, sus alternativas y sus series planificadas.
        Schema::create('zenith_routine_slots', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('routine_id')->constrained('zenith_routines')->cascadeOnDelete();
            $table->smallInteger('position');
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->unique(['routine_id', 'position']);
        });

        Schema::create('zenith_routine_slot_options', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('routine_slot_id')->constrained('zenith_routine_slots')->cascadeOnDelete();
            $table->foreignUuid('exercise_id')->constrained('zenith_exercises')->restrictOnDelete();
            // La posición 0 es el ejercicio principal; las siguientes, alternativas.
            $table->smallInteger('position');
            $table->timestampTz('created_at');

            $table->unique(['routine_slot_id', 'position']);
            $table->unique(['routine_slot_id', 'exercise_id']);
            $table->index('exercise_id');
        });
        DB::statement('ALTER TABLE zenith_routine_slot_options ADD CONSTRAINT zenith_routine_slot_options_position_check CHECK (position BETWEEN 0 AND 4)');

        Schema::create('zenith_routine_sets', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('routine_slot_id')->constrained('zenith_routine_slots')->cascadeOnDelete();
            $table->smallInteger('position');
            // W calentamiento, R trabajo, F al fallo.
            $table->char('set_type', 1)->default('R');
            $table->string('set_kind', 10)->default('normal');
            // Número de descensos planificados en una serie descendente.
            $table->smallInteger('planned_drops')->default(0);
            $table->decimal('target_weight_kg', 7, 2)->nullable();
            $table->smallInteger('target_reps')->nullable();
            $table->decimal('target_rpe', 3, 1)->nullable();
            $table->integer('rest_seconds')->nullable();
            $table->timestampsTz();

            $table->unique(['routine_slot_id', 'position']);
        });
        DB::statement("ALTER TABLE zenith_routine_sets ADD CONSTRAINT zenith_routine_sets_type_check CHECK (set_type IN ('W', 'R', 'F'))");
        DB::statement("ALTER TABLE zenith_routine_sets ADD CONSTRAINT zenith_routine_sets_kind_check CHECK (set_kind IN ('normal', 'dropset'))");
        DB::statement("ALTER TABLE zenith_routine_sets ADD CONSTRAINT zenith_routine_sets_drops_check CHECK (planned_drops BETWEEN 0 AND 14 AND (set_kind = 'dropset' OR planned_drops = 0) AND (set_kind = 'normal' OR set_type <> 'W'))");
        DB::statement('ALTER TABLE zenith_routine_sets ADD CONSTRAINT zenith_routine_sets_weight_check CHECK (target_weight_kg IS NULL OR target_weight_kg >= 0)');
        DB::statement('ALTER TABLE zenith_routine_sets ADD CONSTRAINT zenith_routine_sets_reps_check CHECK (target_reps IS NULL OR target_reps > 0)');
        DB::statement('ALTER TABLE zenith_routine_sets ADD CONSTRAINT zenith_routine_sets_rpe_check CHECK (target_rpe IS NULL OR (target_rpe >= 1 AND target_rpe <= 10))');
        DB::statement('ALTER TABLE zenith_routine_sets ADD CONSTRAINT zenith_routine_sets_rest_check CHECK (rest_seconds IS NULL OR rest_seconds >= 0)');

        // Peso corporal: una entrada por día local del usuario, siempre en kilogramos.
        Schema::create('zenith_body_weight_entries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->date('log_date');
            $table->timestampTz('measured_at')->nullable();
            $table->decimal('weight_kg', 6, 2);
            $table->text('note')->nullable();
            $table->timestampsTz();

            $table->unique(['user_id', 'log_date']);
        });
        DB::statement('ALTER TABLE zenith_body_weight_entries ADD CONSTRAINT zenith_body_weight_entries_weight_check CHECK (weight_kg > 0 AND weight_kg <= 1000)');
    }

    public function down(): void
    {
        Schema::dropIfExists('zenith_body_weight_entries');
        Schema::dropIfExists('zenith_routine_sets');
        Schema::dropIfExists('zenith_routine_slot_options');
        Schema::dropIfExists('zenith_routine_slots');
        Schema::dropIfExists('zenith_routines');
        Schema::dropIfExists('zenith_exercises');
        Schema::dropIfExists('zenith_user_settings');
    }
};
