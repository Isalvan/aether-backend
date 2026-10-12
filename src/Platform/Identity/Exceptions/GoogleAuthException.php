<?php

namespace Platform\Identity\Exceptions;

use RuntimeException;

class GoogleAuthException extends RuntimeException
{
    public function __construct(public readonly string $errorCode)
    {
        parent::__construct('No se pudo completar el acceso con Google.');
    }
}
