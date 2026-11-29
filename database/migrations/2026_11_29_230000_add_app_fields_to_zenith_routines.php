<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Descanso en segundos por tipo de serie ({"W": 60, "R": 120, "F": 180}), como `rest` en la aplicación original.
        Schema::table('zenith_routines', function (Blueprint $table): void {
            $table->jsonb('rest')->nullable();
        });
        Schema::table('zenith_exercises', function (Blueprint $table): void {
            $table->jsonb('rest')->nullable();
        });
        Schema::table('zenith_routine_sets', function (Blueprint $table): void {
            // Valores tal como se escribieron en la aplicación (rango «8-10», texto): weight, reps, rpe y target_rpe.
            $table->jsonb('entry')->nullable();
            // Objetivos de cada descenso de una serie descendente, con la misma forma que entry.
            $table->jsonb('drops')->nullable();
        });
        // La aplicación admite un ejercicio principal y hasta 10 alternativas por hueco.
        DB::statement('ALTER TABLE zenith_routine_slot_options DROP CONSTRAINT zenith_routine_slot_options_position_check');
        DB::statement('ALTER TABLE zenith_routine_slot_options ADD CONSTRAINT zenith_routine_slot_options_position_check CHECK (position BETWEEN 0 AND 10)');
        DB::statement("ALTER TABLE zenith_routine_sets ADD CONSTRAINT zenith_routine_sets_drops_shape_check CHECK (drops IS NULL OR (jsonb_typeof(drops) = 'array' AND jsonb_array_length(drops) = planned_drops))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE zenith_routine_sets DROP CONSTRAINT zenith_routine_sets_drops_shape_check');
        DB::statement('DELETE FROM zenith_routine_slot_options WHERE position > 4');
        DB::statement('ALTER TABLE zenith_routine_slot_options DROP CONSTRAINT zenith_routine_slot_options_position_check');
        DB::statement('ALTER TABLE zenith_routine_slot_options ADD CONSTRAINT zenith_routine_slot_options_position_check CHECK (position BETWEEN 0 AND 4)');
        Schema::table('zenith_routine_sets', function (Blueprint $table): void {
            $table->dropColumn(['entry', 'drops']);
        });
        Schema::table('zenith_exercises', function (Blueprint $table): void {
            $table->dropColumn('rest');
        });
        Schema::table('zenith_routines', function (Blueprint $table): void {
            $table->dropColumn('rest');
        });
    }
};
