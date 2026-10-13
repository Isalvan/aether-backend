<?php

namespace Zenith\BodyWeight\Exceptions;

use Zenith\Shared\Exceptions\ZenithException;

class BodyWeightNotFound extends ZenithException
{
    public function __construct()
    {
        parent::__construct('Entrada de peso corporal no encontrada.', 404);
    }
}
