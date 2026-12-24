<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Biblioteca ilustrada de la nueva app de Zenith: 384 ejercicios del sistema más, con la clave
 * estable que usa la app (por ejemplo "bulgarian-split-squat"). Los 35 de siempre no cambian.
 */
return new class extends Migration
{
    private const FILE = 'zenith/exercise-library.json';

    public function up(): void
    {
        $rows = json_decode((string) file_get_contents(resource_path(self::FILE)), true, 8, JSON_THROW_ON_ERROR);
        $now = now();
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('zenith_exercises')->insertOrIgnore(array_map(fn (array $row): array => [
                'id' => (string) Str::uuid7(), 'owner_user_id' => null, 'system_key' => $row[0],
                'name' => $row[1], 'normalized_name' => mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', $row[1])), 'UTF-8'),
                'muscle_code' => $row[2], 'equipment_code' => $row[3], 'is_active' => true,
                'created_at' => $now, 'updated_at' => $now,
            ], $chunk));
        }
    }

    public function down(): void
    {
        $rows = json_decode((string) file_get_contents(resource_path(self::FILE)), true, 8, JSON_THROW_ON_ERROR);
        DB::table('zenith_exercises')->whereNull('owner_user_id')->whereIn('system_key', array_column($rows, 0))->delete();
    }
};
