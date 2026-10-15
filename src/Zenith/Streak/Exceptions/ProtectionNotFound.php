<?php

namespace Zenith\Streak\Exceptions;

use Zenith\Shared\Exceptions\ZenithException;

class ProtectionNotFound extends ZenithException
{
    public function __construct()
    {
        parent::__construct('Justificante no encontrado.', 404);
    }
}
