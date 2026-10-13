<?php

namespace Flowt\Transactions\Exceptions;

class NoWalletAvailable extends TransactionRejected
{
    public function __construct()
    {
        parent::__construct('No hay ninguna cartera activa a la que asignar el movimiento. Crea una cartera o indica una.', 'wallet_id');
    }
}
