<?php

namespace Platform\Identity\Exceptions;

use InvalidArgumentException;

class LastAdminException extends InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('Debe quedar al menos un administrador activo y no eliminado.');
    }
}
