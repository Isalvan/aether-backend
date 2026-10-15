<?php

namespace Flowt\Transactions\Exceptions;

class TransactionNotPosted extends TransactionRejected
{
    public function __construct()
    {
        parent::__construct('Solo se puede editar un movimiento contabilizado.', 'transaction', 409);
    }
}
