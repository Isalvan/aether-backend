<?php

namespace Flowt\Transactions\Exceptions;

class CurrencyMismatch extends TransactionRejected
{
    public function __construct(string $field)
    {
        parent::__construct('Todas las carteras deben tener la misma divisa.', $field);
    }
}
