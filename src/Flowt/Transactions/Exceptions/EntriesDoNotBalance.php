<?php

namespace Flowt\Transactions\Exceptions;

class EntriesDoNotBalance extends TransactionRejected
{
    public function __construct(string $field = 'entries')
    {
        parent::__construct('Los asientos deben ser válidos, sin repetir carteras y cuadrar exactamente con el importe y el tipo del movimiento.', $field);
    }
}
