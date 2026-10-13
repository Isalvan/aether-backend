<?php

namespace Zenith\Routines\Exceptions;

use Zenith\Shared\Exceptions\ZenithException;

class RoutineVersionConflict extends ZenithException
{
    public function __construct(int $currentVersion)
    {
        parent::__construct('La rutina ha cambiado. Vuelve a cargarla antes de guardar.', 409, currentVersion: $currentVersion);
    }
}
