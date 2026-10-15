<?php

namespace Zenith\Workouts\Actions;

use Illuminate\Support\Facades\DB;
use Zenith\Workouts\Models\Workout;

class GetCurrentWorkout
{
    public function execute(string $userId): ?Workout
    {
        return DB::transaction(fn (): ?Workout => Workout::query()->where('user_id', $userId)->where('status', 'in_progress')
            ->sharedLock()->first()?->load(Workout::RELATIONS));
    }
}
