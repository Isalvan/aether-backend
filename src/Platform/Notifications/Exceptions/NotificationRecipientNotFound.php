<?php

namespace Platform\Notifications\Exceptions;

use RuntimeException;

class NotificationRecipientNotFound extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('La cuenta destinataria no existe o está eliminada.');
    }
}
