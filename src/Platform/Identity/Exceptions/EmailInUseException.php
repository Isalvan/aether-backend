<?php

namespace Platform\Identity\Exceptions;

use InvalidArgumentException;

class EmailInUseException extends InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('No se puede restaurar la cuenta: el correo electrónico ya está en uso.');
    }
}
