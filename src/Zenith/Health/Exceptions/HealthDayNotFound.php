<?php

namespace Zenith\Health\Exceptions;

use Zenith\Shared\Exceptions\ZenithException;

class HealthDayNotFound extends ZenithException
{
    public function __construct()
    {
        parent::__construct('Día de salud no encontrado.', 404);
    }
}
