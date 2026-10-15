<?php

namespace Zenith\Workouts\Exceptions;

use Zenith\Shared\Exceptions\ZenithException;

class WorkoutNotFound extends ZenithException
{
    public function __construct()
    {
        parent::__construct('Entrenamiento no encontrado.', 404);
    }
}
