<?php

namespace Flowt\Receipts;

use RuntimeException;

class ReceiptRejected extends RuntimeException
{
    public function __construct(string $message, public readonly string $field = 'transaction', public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
