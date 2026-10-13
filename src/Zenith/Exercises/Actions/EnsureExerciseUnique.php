<?php

namespace Zenith\Exercises\Actions;

use Zenith\Exercises\Models\Exercise;
use Zenith\Shared\Exceptions\ZenithException;

class EnsureExerciseUnique
{
    public function execute(Exercise $exercise): void
    {
        $query = Exercise::query()->where('owner_user_id', $exercise->owner_user_id)
            ->where('normalized_name', $exercise->normalized_name)
            ->where('muscle_code', $exercise->muscle_code)->where('equipment_code', $exercise->equipment_code);
        if ($exercise->exists) {
            $query->where('id', '<>', $exercise->id);
        }
        if ($query->exists()) {
            throw ZenithException::invalid('name', 'Ya existe un ejercicio propio con ese nombre, músculo y equipamiento.');
        }
    }
}
