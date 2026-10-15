<?php

namespace Flowt\Transactions\Exceptions;

class InvalidDistribution extends TransactionRejected
{
    public function __construct()
    {
        parent::__construct('Los porcentajes de aportación de tus carteras superan el 100 %. Corrígelos o indica la cartera.', 'wallet_id');
    }
}
