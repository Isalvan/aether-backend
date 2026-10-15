<?php

namespace Automation\Penalties\Exceptions;

use DomainException;

class InvalidPenaltyRule extends DomainException
{
    /** @param array<string, list<string>> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('La regla de penalización no es válida.');
    }
}
