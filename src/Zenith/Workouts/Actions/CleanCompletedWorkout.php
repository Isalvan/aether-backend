<?php

namespace Zenith\Workouts\Actions;

use Illuminate\Support\Facades\DB;
use Zenith\Shared\Exceptions\ZenithException;
use Zenith\Workouts\Models\Workout;
use Zenith\Workouts\Models\WorkoutExercise;
use Zenith\Workouts\Models\WorkoutSet;

class CleanCompletedWorkout
{
    public function execute(Workout $workout): void
    {
        $ids = $workout->exercises()->pluck('id');
        WorkoutSet::query()->whereIn('workout_exercise_id', $ids)->whereNull('parent_set_id')->where(fn ($query) => $query->whereNull('reps')->orWhere('reps', '<=', 0))->delete();
        // Preserve partially entered drops. A planned target alone is not performed data.
        WorkoutSet::query()->whereIn('workout_exercise_id', $ids)->whereNotNull('parent_set_id')->whereNull('weight_kg')->whereNull('reps')->whereNull('rpe')->delete();
        WorkoutExercise::query()->where('workout_id', $workout->id)->whereDoesntHave('allSets')->delete();
        if (! WorkoutSet::query()->whereIn('workout_exercise_id', $ids)->whereNull('parent_set_id')->exists()) {
            throw new ZenithException('No hay ninguna serie completada.');
        }
        // Remove gaps left by cleanup without risking a unique-position collision.
        $workout->load('exercises.allSets');
        DB::table('zenith_workout_exercises')->where('workout_id', $workout->id)->update(['position' => DB::raw('-position - 1')]);
        DB::table('zenith_workout_sets')->whereIn('workout_exercise_id', $ids)->update(['position' => DB::raw('-position - 1')]);
        foreach ($workout->exercises as $ei => $exercise) {
            DB::table('zenith_workout_exercises')->where('id', $exercise->id)->update(['position' => $ei]);
            foreach ($exercise->mainSets() as $si => $set) {
                DB::table('zenith_workout_sets')->where('id', $set->id)->update(['position' => $si]);
                foreach ($exercise->allSets->where('parent_set_id', $set->id)->values() as $di => $drop) {
                    DB::table('zenith_workout_sets')->where('id', $drop->id)->update(['position' => $di]);
                }
            }
        }
        $workout->load(Workout::RELATIONS);
    }
}
