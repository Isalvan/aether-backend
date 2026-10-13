<?php

namespace Zenith\Exercises\Exceptions;

use Zenith\Shared\Exceptions\ZenithException;

class ExerciseNotFound extends ZenithException
{
    public function __construct()
    {
        parent::__construct('Ejercicio no encontrado.', 404);
    }
}
