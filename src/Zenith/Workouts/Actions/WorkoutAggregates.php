<?php

namespace Zenith\Workouts\Actions;

use Illuminate\Support\Facades\DB;

class WorkoutAggregates
{
    public const VOLUME_SQL = 'CASE WHEN sets.weight_kg > 0 AND sets.reps > 0 THEN sets.weight_kg * sets.reps ELSE 0 END';

    public const COMPLETED_SQL = 'CASE WHEN sets.parent_set_id IS NULL AND sets.reps > 0 THEN 1 ELSE 0 END';

    public const EFFECTIVE_SQL = "CASE WHEN sets.parent_set_id IS NULL AND sets.reps > 0 AND sets.set_type <> 'W' THEN 1 ELSE 0 END";

    public const EMPTY = ['total_volume_kg' => 0.0, 'completed_sets_count' => 0, 'exercises_count' => 0];

    /** @param array<array-key, string> $ids
     * @return array<string, array<string, mixed>>
     */
    public function execute(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = DB::table('zenith_workout_exercises as exercises')
            ->leftJoin('zenith_workout_sets as sets', 'sets.workout_exercise_id', '=', 'exercises.id')
            ->whereIn('exercises.workout_id', $ids)->groupBy('exercises.workout_id')
            ->select('exercises.workout_id')->selectRaw('COUNT(DISTINCT exercises.id) as exercises_count')
            ->selectRaw('SUM('.self::VOLUME_SQL.') as volume')
            ->selectRaw('SUM('.self::COMPLETED_SQL.') as completed')
            ->selectRaw('SUM('.self::EFFECTIVE_SQL.') as effective')->get();
        $result = [];
        foreach ($rows as $row) {
            $result[$row->workout_id] = ['total_volume_kg' => (float) $row->volume, 'completed_sets_count' => (int) $row->completed, 'exercises_count' => (int) $row->exercises_count, 'effective_sets_count' => (int) $row->effective];
        }

        return $result;
    }
}
