<?php

namespace Flowt\Transactions\Exceptions;

use RuntimeException;

class NegativeWalletDebt extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('No se puede anular: dejaría una deuda entre carteras en negativo. Anula antes las devoluciones posteriores.');
    }
}
