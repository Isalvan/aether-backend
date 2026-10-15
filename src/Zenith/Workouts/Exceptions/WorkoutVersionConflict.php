<?php

namespace Zenith\Workouts\Exceptions;

use Zenith\Shared\Exceptions\ZenithException;

class WorkoutVersionConflict extends ZenithException
{
    public function __construct(int $version)
    {
        parent::__construct('El entrenamiento ha cambiado. Recarga la versión actual.', 409, currentVersion: $version);
    }
}
