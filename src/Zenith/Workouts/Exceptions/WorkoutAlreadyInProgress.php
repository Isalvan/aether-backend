<?php

namespace Zenith\Workouts\Exceptions;

use Zenith\Shared\Exceptions\ZenithException;

class WorkoutAlreadyInProgress extends ZenithException
{
    public function __construct(public readonly string $workoutId)
    {
        parent::__construct('Ya hay un entrenamiento en curso.', 409);
    }
}
