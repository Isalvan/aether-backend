<?php

namespace Tests\Support\Mail;

use Flowt\Mail\Contracts\PubSubClient;
use Flowt\Mail\PubSubMessage;
use RuntimeException;

class FakePubSubClient implements PubSubClient
{
    /** @var list<PubSubMessage> */
    public array $messages = [];

    /** @var list<string> */
    public array $acknowledged = [];

    /** @var list<string> */
    public array $subscriptions = [];

    public bool $failPull = false;

    public bool $failAck = false;

    public function pull(string $subscription, int $maxMessages = 1): array
    {
        $this->subscriptions[] = $subscription;
        if ($this->failPull) {
            throw new RuntimeException('Fallo sintético con token-confidencial-sintetico.');
        }

        return array_splice($this->messages, 0, $maxMessages);
    }

    public function acknowledge(string $subscription, string $ackId): void
    {
        if ($this->failAck) {
            throw new RuntimeException('Fallo sintético con token-confidencial-sintetico.');
        }
        $this->acknowledged[] = $ackId;
    }
}
