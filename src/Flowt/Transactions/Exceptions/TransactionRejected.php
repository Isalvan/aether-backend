<?php

namespace Flowt\Transactions\Exceptions;

use RuntimeException;

abstract class TransactionRejected extends RuntimeException
{
    public function __construct(string $message, public readonly string $field, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
