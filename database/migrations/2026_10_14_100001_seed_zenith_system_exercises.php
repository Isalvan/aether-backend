<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    /** @var list<array{string, string, string, string}> */
    private const EXERCISES = [
        ['chest', 'bench-press', 'PRESS DE BANCA', 'barbell'],
        ['chest', 'incline-db-press', 'PRESS INCLINADO MANCUERNAS', 'dumbbell'],
        ['chest', 'cable-fly', 'CRUCES EN POLEA', 'cable'],
        ['chest', 'chest-press-machine', 'PRESS PECHO MÁQUINA', 'machine'],
        ['chest', 'flat-machine-press', 'PRESS PLANO MÁQUINA', 'machine'],
        ['chest', 'flat-db-press', 'PRESS PLANO MANCUERNAS', 'dumbbell'],
        ['chest', 'chest-fly-machine', 'APERTURAS DE PECHO', 'machine'],
        ['chest', 'incline-machine-press', 'PRESS INCLINADO MÁQUINA', 'machine'],
        ['back', 'pull-ups', 'DOMINADAS', 'bodyweight'],
        ['back', 'lat-pulldown', 'JALÓN AL PECHO', 'machine'],
        ['back', 'barbell-row', 'REMO CON BARRA', 'barbell'],
        ['back', 'seated-cable-row', 'REMO EN POLEA', 'cable'],
        ['back', 'machine-row', 'REMO EN MÁQUINA', 'machine'],
        ['back', 'unilateral-lat-pulldown', 'DORSAL CONVERGENTE UNILATERAL', 'machine'],
        ['back', 'cable-pulldown', 'JALÓN CON POLEA', 'machine'],
        ['back', 'dumbbell-row', 'REMO CON MANCUERNAS', 'dumbbell'],
        ['back', 'underhand-machine-row', 'REMO SUPINO', 'machine'],
        ['legs', 'squat', 'SENTADILLA', 'barbell'],
        ['legs', 'leg-press', 'PRENSA DE PIERNAS', 'machine'],
        ['legs', 'leg-extension', 'EXTENSIÓN DE PIERNAS', 'machine'],
        ['legs', 'leg-curl', 'CURL FEMORAL', 'machine'],
        ['legs', 'calf-raise', 'ELEVACIÓN DE TALONES', 'machine'],
        ['legs', 'machine-hip-thrust', 'HIP THRUST EN MÁQUINA', 'machine'],
        ['legs', 'hip-abduction-machine', 'ABDUCCIÓN DE CADERA', 'machine'],
        ['legs', 'machine-adductors', 'ADUCTORES MÁQUINA', 'machine'],
        ['shoulders', 'overhead-press', 'PRESS MILITAR', 'barbell'],
        ['shoulders', 'lateral-raise', 'ELEVACIONES LATERALES', 'dumbbell'],
        ['shoulders', 'face-pulls', 'FACE PULLS', 'cable'],
        ['shoulders', 'seated-db-overhead-press', 'PRESS MILITAR MANCUERNAS', 'dumbbell'],
        ['arms', 'bicep-curl-db', 'CURL DE BICEPS', 'dumbbell'],
        ['arms', 'tricep-pushdown', 'TRICEP PUSHDOWN', 'cable'],
        ['arms', 'hammer-curl', 'CURL MARTILLO', 'dumbbell'],
        ['arms', 'overhead-cable-tricep-extension', 'TRICEPS TRASNUCA POLEA', 'cable'],
        ['arms', 'machine-tricep-extension', 'EXTENSIÓN DE TRICEPS', 'machine'],
        ['arms', 'machine-bicep-curl', 'CURL BÍCEPS MÁQUINA', 'machine'],
    ];

    public function up(): void
    {
        foreach (self::EXERCISES as [$muscle, $key, $name, $equipment]) {
            DB::table('zenith_exercises')->insertOrIgnore([
                'id' => (string) Str::uuid7(), 'owner_user_id' => null, 'system_key' => $key,
                'name' => $name, 'normalized_name' => $name, 'muscle_code' => $muscle,
                'equipment_code' => $equipment, 'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('zenith_exercises')->whereNull('owner_user_id')->whereIn('system_key', array_column(self::EXERCISES, 1))->delete();
    }
};
