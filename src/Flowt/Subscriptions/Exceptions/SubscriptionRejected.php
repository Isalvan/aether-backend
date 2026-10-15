<?php

namespace Flowt\Subscriptions\Exceptions;

use RuntimeException;

class SubscriptionRejected extends RuntimeException
{
    public function __construct(string $message, public readonly string $field = 'subscription', public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
