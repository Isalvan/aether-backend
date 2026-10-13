<?php

namespace Zenith\Workouts\Actions;

use Illuminate\Support\Str;
use Zenith\Workouts\Exceptions\WorkoutNotFound;
use Zenith\Workouts\Models\Workout;

class GetWorkout
{
    public function execute(string $userId, string $id, bool $lock = false): Workout
    {
        if (! Str::isUuid($id)) {
            throw new WorkoutNotFound;
        }
        $query = Workout::query()->where('user_id', $userId)->whereKey($id);
        if ($lock) {
            $query->lockForUpdate();
        } else {
            $query->with(Workout::RELATIONS);
        }

        return $query->first() ?? throw new WorkoutNotFound;
    }
}
