<?php

namespace Flowt\Settings\Exceptions;

use RuntimeException;

class PinRejected extends RuntimeException
{
    public function __construct(public readonly int $status)
    {
        parent::__construct(match ($status) {
            409 => 'No hay un PIN configurado.',
            423 => 'PIN bloqueado temporalmente. Inténtalo más tarde.',
            default => 'El PIN no es correcto.',
        });
    }
}
