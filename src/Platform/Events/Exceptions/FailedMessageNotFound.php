<?php

namespace Platform\Events\Exceptions;

use RuntimeException;

class FailedMessageNotFound extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Mensaje fallido no encontrado.');
    }
}
