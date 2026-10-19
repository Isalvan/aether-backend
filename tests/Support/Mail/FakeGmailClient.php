<?php

namespace Tests\Support\Mail;

use Closure;
use Flowt\Mail\Clients\RestGmailClient;
use Flowt\Mail\Contracts\GmailClient;
use Flowt\Mail\GmailMessage;
use Flowt\Mail\Models\MailConnection;
use RuntimeException;

class FakeGmailClient implements GmailClient
{
    /** @var list<string> */
    public array $ids = ['mensaje-sintetico'];

    /** @var array<string, GmailMessage> */
    public array $messages = [];

    public bool $failListing = false;

    public bool $failReading = false;

    public int $reads = 0;

    public int $exchanges = 0;

    public ?string $state = null;

    public ?Closure $duringListing = null;

    /** @var list<string> */
    public array $listedUsers = [];

    /** @var list<array{user_id: string, topic: string}> */
    public array $watches = [];

    /** @var list<string> */
    public array $stops = [];

    public bool $failWatch = false;

    public bool $failStop = false;

    public function authorizationUrl(string $state): string
    {
        $this->state = $state;

        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'scope' => RestGmailClient::SCOPE, 'state' => $state, 'access_type' => 'offline', 'prompt' => 'consent',
        ]);
    }

    public function exchangeCode(string $code): array
    {
        $this->exchanges++;

        return ['account' => 'buzon@example.test', 'token' => [
            'access_token' => 'acceso-sintetico', 'refresh_token' => 'renovacion-sintetica', 'expires_at' => now()->timestamp + 3600,
        ], 'history_id' => '123'];
    }

    public function listMessageIds(MailConnection $connection, array $senders): array
    {
        $this->listedUsers[] = $connection->user_id;
        if ($this->failListing) {
            throw new RuntimeException('Fallo simulado de Gmail.');
        }
        if ($this->duringListing !== null) {
            ($this->duringListing)();
        }

        return $this->ids;
    }

    public function readMessage(MailConnection $connection, string $messageId): GmailMessage
    {
        $this->reads++;
        if ($this->failReading || ! isset($this->messages[$messageId])) {
            throw new RuntimeException('Fallo simulado de lectura.');
        }

        return $this->messages[$messageId];
    }

    public function watch(MailConnection $connection, string $topic): array
    {
        $this->watches[] = ['user_id' => $connection->user_id, 'topic' => $topic];
        if ($this->failWatch) {
            throw new RuntimeException('Fallo simulado de vigilancia.');
        }

        return ['history_id' => '456', 'expires_at' => now()->addDays(7)->timestamp];
    }

    public function stop(MailConnection $connection): void
    {
        $this->stops[] = $connection->user_id;
        if ($this->failStop) {
            throw new RuntimeException('Fallo simulado al detener vigilancia.');
        }
    }
}
