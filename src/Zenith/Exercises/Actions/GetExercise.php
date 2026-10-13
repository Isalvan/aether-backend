<?php

namespace Zenith\Exercises\Actions;

use Illuminate\Support\Str;
use Zenith\Exercises\Exceptions\ExerciseNotFound;
use Zenith\Exercises\Models\Exercise;

class GetExercise
{
    public function execute(string $userId, string $id, bool $lock = false): Exercise
    {
        if (! Str::isUuid($id)) {
            throw new ExerciseNotFound;
        }
        $query = Exercise::visibleTo($userId)->whereKey($id);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first() ?? throw new ExerciseNotFound;
    }
}
