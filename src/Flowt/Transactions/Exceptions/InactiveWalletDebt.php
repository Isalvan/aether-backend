<?php

namespace Flowt\Transactions\Exceptions;

use RuntimeException;

class InactiveWalletDebt extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('No se puede anular: dejaría deuda pendiente en una cartera inactiva.');
    }
}
