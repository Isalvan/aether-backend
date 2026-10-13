<?php

namespace Flowt\Transactions\Exceptions;

class TransactionVoided extends TransactionRejected
{
    public function __construct()
    {
        parent::__construct('Un movimiento anulado no se puede editar.', 'transaction', 409);
    }
}
