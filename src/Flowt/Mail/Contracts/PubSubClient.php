<?php

namespace Flowt\Mail\Contracts;

use Flowt\Mail\PubSubMessage;

interface PubSubClient
{
    /** @return list<PubSubMessage> */
    public function pull(string $subscription, int $maxMessages = 1): array;

    public function acknowledge(string $subscription, string $ackId): void;
}
