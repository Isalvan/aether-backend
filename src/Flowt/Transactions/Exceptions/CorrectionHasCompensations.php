<?php

namespace Flowt\Transactions\Exceptions;

class CorrectionHasCompensations extends TransactionRejected
{
    public function __construct()
    {
        parent::__construct('Quita antes las compensaciones de este movimiento.', 'transaction', 409);
    }
}
