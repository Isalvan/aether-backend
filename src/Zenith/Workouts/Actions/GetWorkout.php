<?php

namespace Zenith\Workouts\Actions;

use Illuminate\Support\Facades\DB;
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
            return $query->lockForUpdate()->first() ?? throw new WorkoutNotFound;
        }

        // El documento se lee en varias consultas: el bloqueo compartido evita mezclar dos versiones
        // si otro cliente lo está guardando a la vez.
        return DB::transaction(function () use ($query): Workout {
            $workout = $query->sharedLock()->first() ?? throw new WorkoutNotFound;

            return $workout->load(Workout::RELATIONS);
        });
    }
}
