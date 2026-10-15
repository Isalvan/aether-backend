<?php

namespace Flowt\Transactions\Exceptions;

class TransactionHasPenalty extends TransactionRejected
{
    public function __construct()
    {
        parent::__construct('No se puede corregir ni modificar el importe, el tipo o las carteras de una multa automática.', 'transaction', 409);
    }
}
