<?php

namespace Flowt\Transactions\Exceptions;

class TransferOverflowToSource extends TransactionRejected
{
    public function __construct(string $message = 'La cartera destino está llena y el excedente volvería a la cartera de origen.')
    {
        parent::__construct($message, 'to_wallet_id');
    }
}
