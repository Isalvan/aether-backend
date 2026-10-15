<?php

namespace Flowt\Transactions\Exceptions;

use RuntimeException;

class ConflictingWalletDebt extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('No se puede anular: restauraría deuda con otra prestamista. Salda primero la deuda pendiente actual.');
    }
}
