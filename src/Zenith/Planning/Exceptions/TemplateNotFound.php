<?php

namespace Zenith\Planning\Exceptions;

use Zenith\Shared\Exceptions\ZenithException;

class TemplateNotFound extends ZenithException
{
    public function __construct()
    {
        parent::__construct('Plantilla no encontrada.', 404);
    }
}
