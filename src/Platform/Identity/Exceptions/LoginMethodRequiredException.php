<?php

namespace Platform\Identity\Exceptions;

use InvalidArgumentException;

class LoginMethodRequiredException extends InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('Establece una contraseña antes de desvincular Google.');
    }
}
