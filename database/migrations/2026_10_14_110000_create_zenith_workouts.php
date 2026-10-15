<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Sesión de entrenamiento, de fuerza o de cardio. Las completadas son el registro canónico:
        // volumen, marcas y rachas se derivan de ellas.
        Schema::create('zenith_workouts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('routine_id')->nullable()->constrained('zenith_routines')->nullOnDelete();
            $table->string('session_type', 20)->default('strength');
            $table->string('status', 20)->default('in_progress');
            $table->string('name', 200);
            $table->text('notes')->nullable();
            // Escala de esfuerzo con la que se anotó la sesión; no cambia si el usuario cambia sus ajustes.
            $table->string('effort_scale', 20)->default('rpe');
            $table->timestampTz('started_at');
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            // Día del entrenamiento en la zona horaria del usuario cuando empezó. Es la fecha que manda
            // para semanas, rachas y calendario, y no cambia si el usuario cambia de zona horaria después.
            $table->date('local_date');
            // Control de concurrencia optimista del documento completo.
            $table->integer('version')->default(1);
            $table->timestampsTz();

            $table->index(['user_id', 'status', 'updated_at']);
            $table->index(['user_id', 'session_type', 'completed_at']);
            $table->index(['user_id', 'local_date']);
        });
        DB::statement("ALTER TABLE zenith_workouts ADD CONSTRAINT zenith_workouts_type_check CHECK (session_type IN ('strength', 'cardio'))");
        DB::statement("ALTER TABLE zenith_workouts ADD CONSTRAINT zenith_workouts_status_check CHECK (status IN ('in_progress', 'completed', 'cancelled'))");
        DB::statement("ALTER TABLE zenith_workouts ADD CONSTRAINT zenith_workouts_effort_scale_check CHECK (effort_scale IN ('rpe', 'rir'))");
        DB::statement("ALTER TABLE zenith_workouts ADD CONSTRAINT zenith_workouts_completed_check CHECK ((status = 'completed') = (completed_at IS NOT NULL) AND (completed_at IS NULL OR completed_at >= started_at))");
        DB::statement("ALTER TABLE zenith_workouts ADD CONSTRAINT zenith_workouts_cancelled_check CHECK ((status = 'cancelled') = (cancelled_at IS NOT NULL))");
        DB::statement('CREATE INDEX zenith_workouts_history_index ON zenith_workouts (user_id, completed_at DESC, id DESC)');
        // Una sola sesión en curso por cuenta.
        DB::statement("CREATE UNIQUE INDEX zenith_workouts_one_in_progress_index ON zenith_workouts (user_id) WHERE status = 'in_progress'");

        // Ejercicio realmente hecho. Guarda una instantánea del catálogo: renombrar o archivar un ejercicio
        // no reescribe el historial.
        Schema::create('zenith_workout_exercises', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workout_id')->constrained('zenith_workouts')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('routine_slot_id')->nullable()->constrained('zenith_routine_slots')->nullOnDelete();
            $table->foreignUuid('exercise_id')->nullable()->constrained('zenith_exercises')->nullOnDelete();
            $table->smallInteger('position');
            $table->string('exercise_name_snapshot', 160);
            $table->string('muscle_code_snapshot', 50);
            $table->string('equipment_code_snapshot', 50);
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->unique(['workout_id', 'position']);
            $table->index(['user_id', 'exercise_id']);
        });

        // Serie realizada. Los descensos de una serie descendente son filas hijas de la serie principal.
        Schema::create('zenith_workout_sets', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workout_exercise_id')->constrained('zenith_workout_exercises')->cascadeOnDelete();
            $table->uuid('parent_set_id')->nullable();
            $table->foreignUuid('routine_set_id')->nullable()->constrained('zenith_routine_sets')->nullOnDelete();
            // Posición dentro del ejercicio (series principales) o dentro de la serie (descensos).
            $table->smallInteger('position');
            $table->char('set_type', 1)->default('R');
            $table->string('set_kind', 10)->default('normal');
            $table->decimal('weight_kg', 7, 2)->nullable();
            $table->smallInteger('reps')->nullable();
            $table->decimal('rpe', 3, 1)->nullable();
            $table->decimal('target_rpe', 3, 1)->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampsTz();

            $table->index(['workout_exercise_id', 'position']);
            $table->index('parent_set_id');
        });
        // La referencia a la propia tabla se añade después de crearla, cuando ya existe su clave primaria.
        Schema::table('zenith_workout_sets', function (Blueprint $table): void {
            $table->foreign('parent_set_id')->references('id')->on('zenith_workout_sets')->cascadeOnDelete();
        });
        DB::statement("ALTER TABLE zenith_workout_sets ADD CONSTRAINT zenith_workout_sets_type_check CHECK (set_type IN ('W', 'R', 'F'))");
        DB::statement("ALTER TABLE zenith_workout_sets ADD CONSTRAINT zenith_workout_sets_kind_check CHECK (set_kind IN ('normal', 'dropset') AND (set_kind = 'normal' OR set_type <> 'W'))");
        DB::statement('ALTER TABLE zenith_workout_sets ADD CONSTRAINT zenith_workout_sets_weight_check CHECK (weight_kg IS NULL OR weight_kg >= 0)');
        DB::statement('ALTER TABLE zenith_workout_sets ADD CONSTRAINT zenith_workout_sets_reps_check CHECK (reps IS NULL OR reps >= 0)');
        DB::statement('ALTER TABLE zenith_workout_sets ADD CONSTRAINT zenith_workout_sets_rpe_check CHECK ((rpe IS NULL OR (rpe >= 0 AND rpe <= 10)) AND (target_rpe IS NULL OR (target_rpe >= 0 AND target_rpe <= 10)))');
        DB::statement('CREATE UNIQUE INDEX zenith_workout_sets_main_position_index ON zenith_workout_sets (workout_exercise_id, position) WHERE parent_set_id IS NULL');
        DB::statement('CREATE UNIQUE INDEX zenith_workout_sets_drop_position_index ON zenith_workout_sets (parent_set_id, position) WHERE parent_set_id IS NOT NULL');

        Schema::create('zenith_cardio_details', function (Blueprint $table): void {
            $table->foreignUuid('workout_id')->primary()->constrained('zenith_workouts')->cascadeOnDelete();
            $table->string('activity_type', 80);
            $table->integer('duration_seconds');
            $table->integer('distance_meters')->nullable();
            $table->integer('calories')->nullable();
            $table->smallInteger('average_heart_rate')->nullable();
            $table->integer('steps')->nullable();
        });
        DB::statement('ALTER TABLE zenith_cardio_details ADD CONSTRAINT zenith_cardio_details_duration_check CHECK (duration_seconds > 0 AND duration_seconds <= 172800)');
        DB::statement('ALTER TABLE zenith_cardio_details ADD CONSTRAINT zenith_cardio_details_values_check CHECK ((distance_meters IS NULL OR distance_meters >= 0) AND (calories IS NULL OR calories >= 0) AND (steps IS NULL OR steps >= 0) AND (average_heart_rate IS NULL OR average_heart_rate BETWEEN 20 AND 260))');

        // Proyección reconstruible de las mejores marcas por ejercicio. Nunca es la única copia de un dato.
        Schema::create('zenith_personal_best_projections', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('exercise_id')->constrained('zenith_exercises')->cascadeOnDelete();
            $table->decimal('max_weight_kg', 7, 2)->nullable();
            $table->smallInteger('max_weight_reps')->nullable();
            $table->foreignUuid('max_weight_set_id')->nullable()->constrained('zenith_workout_sets')->nullOnDelete();
            $table->decimal('max_estimated_1rm_kg', 7, 2)->nullable();
            $table->foreignUuid('max_estimated_1rm_set_id')->nullable()->constrained('zenith_workout_sets')->nullOnDelete();
            $table->foreignUuid('last_workout_exercise_id')->nullable()->constrained('zenith_workout_exercises')->nullOnDelete();
            $table->timestampTz('calculated_at');

            $table->unique(['user_id', 'exercise_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zenith_personal_best_projections');
        Schema::dropIfExists('zenith_cardio_details');
        Schema::dropIfExists('zenith_workout_sets');
        Schema::dropIfExists('zenith_workout_exercises');
        Schema::dropIfExists('zenith_workouts');
    }
};
