<?php

namespace Zenith\Workouts\Actions;

use Zenith\Workouts\Models\Workout;

class GetCurrentWorkout
{
    public function execute(string $userId): ?Workout
    {
        return Workout::query()->where('user_id', $userId)->where('status', 'in_progress')->with(Workout::RELATIONS)->first();
    }
}
