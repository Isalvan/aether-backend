<?php

namespace Zenith\PersonalBests\Actions;

use Zenith\PersonalBests\Models\PersonalBestProjection;
use Zenith\Workouts\Models\Workout;
use Zenith\Workouts\Models\WorkoutExercise;

class WorkoutPersonalBests
{
    /** @return array<string, array<string, mixed>> */
    public function before(string $userId): array
    {
        return PersonalBestProjection::query()->where('user_id', $userId)->get()->mapWithKeys(fn (PersonalBestProjection $projection) => [$projection->exercise_id => $projection->only(['max_weight_kg', 'max_estimated_1rm_kg'])])->all();
    }

    /** @param array<string, array<string, mixed>> $before
     * @return list<array<string, mixed>>
     */
    public function beaten(Workout $workout, array $before): array
    {
        $exercises = $workout->exercises->whereNotNull('exercise_id')->keyBy('exercise_id');
        $sets = $workout->exercises->flatMap(fn (WorkoutExercise $exercise) => $exercise->allSets)->pluck('id')->all();
        $result = [];
        foreach (PersonalBestProjection::query()->where('user_id', $workout->user_id)->whereIn('exercise_id', $exercises->keys()->all())->orderBy('exercise_id')->get() as $projection) {
            foreach (['max_weight' => ['max_weight_kg', 'max_weight_set_id'], 'estimated_1rm' => ['max_estimated_1rm_kg', 'max_estimated_1rm_set_id']] as $kind => [$valueField, $setField]) {
                $value = $projection->getAttribute($valueField);
                $previous = $before[$projection->exercise_id][$valueField] ?? null;
                if (in_array($projection->getAttribute($setField), $sets, true) && ($previous === null || $value > $previous)) {
                    $result[] = ['exercise_id' => $projection->exercise_id, 'name' => $exercises->get($projection->exercise_id)->exercise_name_snapshot, 'kind' => $kind, 'value_kg' => $value, 'previous_value_kg' => $previous];
                }
            }
        }

        return $result;
    }
}
