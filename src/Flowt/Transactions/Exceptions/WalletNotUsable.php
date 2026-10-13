<?php

namespace Flowt\Transactions\Exceptions;

class WalletNotUsable extends TransactionRejected
{
    public function __construct(string $field)
    {
        parent::__construct('La cartera no existe o no está disponible.', $field);
    }
}
