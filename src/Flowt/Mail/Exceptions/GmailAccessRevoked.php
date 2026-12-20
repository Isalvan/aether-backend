<?php

namespace Flowt\Mail\Exceptions;

use RuntimeException;

/**
 * Google rechazó el token de renovación (invalid_grant): el usuario retiró el permiso, cambió la contraseña o
 * caducó (en modo «Testing» de la pantalla de consentimiento caduca a los 7 días). Solo se arregla reconectando.
 */
class GmailAccessRevoked extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Google retiró el acceso a Gmail. Vuelve a conectar Gmail.');
    }
}
