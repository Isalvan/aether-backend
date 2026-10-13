<?php

namespace Zenith\PersonalBests\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Zenith\PersonalBests\Models\PersonalBestProjection;

class RebuildPersonalBests
{
    /**
     * Also safe as a standalone rebuild: nested transactions keep the change and projection atomic.
     * All workout writers acquire this same account lock first.
     *
     * @param  array<array-key, string>|null  $exerciseIds
     */
    public function execute(string $userId, ?array $exerciseIds = null): void
    {
        DB::transaction(function () use ($userId, $exerciseIds): void {
            User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
            $query = DB::table('zenith_workout_sets as sets')
                ->join('zenith_workout_exercises as exercises', 'exercises.id', '=', 'sets.workout_exercise_id')
                ->join('zenith_workouts as workouts', 'workouts.id', '=', 'exercises.workout_id')
                ->where('workouts.user_id', $userId)->where('exercises.user_id', $userId)
                ->where('workouts.status', 'completed')->whereNotNull('exercises.exercise_id')
                ->whereNull('sets.parent_set_id')->where('sets.set_type', '<>', 'W')
                ->where('sets.weight_kg', '>', 0)->where('sets.reps', '>', 0)
                ->select(['sets.id', 'sets.weight_kg', 'sets.reps', 'exercises.exercise_id', 'exercises.id as workout_exercise_id'])
                ->orderBy('workouts.completed_at')->orderBy('sets.id');
            $projectionQuery = PersonalBestProjection::query()->where('user_id', $userId);
            if ($exerciseIds !== null) {
                $exerciseIds = array_values(array_unique($exerciseIds));
                $query->whereIn('exercises.exercise_id', $exerciseIds);
                $projectionQuery->whereIn('exercise_id', $exerciseIds);
            }
            $existing = $projectionQuery->get()->keyBy('exercise_id');
            $groups = $query->get()->groupBy('exercise_id');
            foreach ($groups as $exerciseId => $sets) {
                $weightWinner = null;
                $rmWinner = null;
                $bestRm = 0.0;
                foreach ($sets as $set) {
                    $rm = EstimatedOneRepMax::calculate((float) $set->weight_kg, (int) $set->reps);
                    if ($weightWinner === null || (float) $set->weight_kg > (float) $weightWinner->weight_kg || ((float) $set->weight_kg === (float) $weightWinner->weight_kg && (int) $set->reps > (int) $weightWinner->reps)) {
                        $weightWinner = $set;
                    }
                    if ($rmWinner === null || $rm > $bestRm) {
                        $rmWinner = $set;
                        $bestRm = $rm;
                    }
                }
                $projection = $existing->get($exerciseId) ?? new PersonalBestProjection;
                $projection->user_id = $userId;
                $projection->exercise_id = $exerciseId;
                $projection->max_weight_kg = (float) $weightWinner->weight_kg;
                $projection->max_weight_reps = (int) $weightWinner->reps;
                $projection->max_weight_set_id = $weightWinner->id;
                $projection->max_estimated_1rm_kg = $bestRm;
                $projection->max_estimated_1rm_set_id = $rmWinner->id;
                $projection->last_workout_exercise_id = $sets->last()->workout_exercise_id;
                // An unchanged rebuild preserves the projection, including calculated_at and its UUID.
                if (! $projection->exists || $projection->isDirty()) {
                    $projection->setAttribute('calculated_at', now());
                    $projection->save();
                }
            }
            $projectionQuery->whereNotIn('exercise_id', $groups->keys()->all())->delete();
        });
    }
}
