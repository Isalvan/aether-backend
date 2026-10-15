<?php

namespace Zenith\Routines\Exceptions;

use Zenith\Shared\Exceptions\ZenithException;

class RoutineNotFound extends ZenithException
{
    public function __construct()
    {
        parent::__construct('Rutina no encontrada.', 404);
    }
}
