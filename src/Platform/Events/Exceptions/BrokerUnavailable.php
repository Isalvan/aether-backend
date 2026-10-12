<?php

namespace Platform\Events\Exceptions;

use RuntimeException;
use Throwable;

class BrokerUnavailable extends RuntimeException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('El broker de mensajes no está disponible.', 0, $previous);
    }
}
