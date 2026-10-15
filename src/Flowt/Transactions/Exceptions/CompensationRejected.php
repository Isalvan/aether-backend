<?php

namespace Flowt\Transactions\Exceptions;

class CompensationRejected extends TransactionRejected
{
    public function __construct(string $message, string $field = 'allocations')
    {
        parent::__construct($message, $field);
    }
}
