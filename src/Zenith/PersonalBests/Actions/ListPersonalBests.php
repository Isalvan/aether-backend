<?php

namespace Zenith\PersonalBests\Actions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ListPersonalBests
{
    /** @return list<array<string, mixed>> */
    public function execute(string $userId, ?string $muscle = null): array
    {
        $query = DB::table('zenith_personal_best_projections as bests')
            ->join('zenith_exercises as exercises', 'exercises.id', '=', 'bests.exercise_id')
            ->leftJoin('zenith_workout_sets as weight_set', 'weight_set.id', '=', 'bests.max_weight_set_id')
            ->leftJoin('zenith_workout_exercises as weight_exercise', 'weight_exercise.id', '=', 'weight_set.workout_exercise_id')
            ->leftJoin('zenith_workouts as weight_workout', 'weight_workout.id', '=', 'weight_exercise.workout_id')
            ->leftJoin('zenith_workout_sets as rm_set', 'rm_set.id', '=', 'bests.max_estimated_1rm_set_id')
            ->leftJoin('zenith_workout_exercises as rm_exercise', 'rm_exercise.id', '=', 'rm_set.workout_exercise_id')
            ->leftJoin('zenith_workouts as rm_workout', 'rm_workout.id', '=', 'rm_exercise.workout_id')
            ->where('bests.user_id', $userId)
            ->where(fn ($query) => $query->whereNull('exercises.owner_user_id')->orWhere('exercises.owner_user_id', $userId))
            ->select(['bests.*', 'exercises.name', 'exercises.muscle_code', 'exercises.equipment_code', 'exercises.owner_user_id', 'exercises.is_active', 'weight_workout.local_date as weight_date', 'rm_workout.local_date as rm_date']);
        if ($muscle !== null) {
            $query->where('exercises.muscle_code', $muscle);
        }

        return array_values($query->orderBy('exercises.name')->orderBy('exercises.id')->get()->map(fn ($row) => [
            'exercise' => ['id' => $row->exercise_id, 'name' => $row->name, 'muscle_code' => $row->muscle_code, 'equipment_code' => $row->equipment_code, 'is_system' => $row->owner_user_id === null, 'is_active' => (bool) $row->is_active],
            'max_weight_kg' => (float) $row->max_weight_kg, 'max_weight_reps' => (int) $row->max_weight_reps,
            'max_weight_date' => $row->weight_date, 'max_estimated_1rm_kg' => (float) $row->max_estimated_1rm_kg,
            'max_estimated_1rm_date' => $row->rm_date, 'calculated_at' => Carbon::parse($row->calculated_at)->toISOString(),
        ])->all());
    }
}
