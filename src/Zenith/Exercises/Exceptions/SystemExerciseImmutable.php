<?php

namespace Zenith\Exercises\Exceptions;

use Zenith\Shared\Exceptions\ZenithException;

class SystemExerciseImmutable extends ZenithException
{
    public function __construct()
    {
        parent::__construct('Los ejercicios del sistema no se pueden modificar.', 403);
    }
}
