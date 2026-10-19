<?php

namespace Flowt\Mail\Contracts;

use Flowt\Mail\GmailMessage;
use Flowt\Mail\Models\MailConnection;

interface GmailClient
{
    public function authorizationUrl(string $state): string;

    /** @return array{account: string, token: array{access_token: string, refresh_token: string, expires_at: int}, history_id: string|null} */
    public function exchangeCode(string $code): array;

    /** @param list<string> $senders
     * @return list<string>
     */
    public function listMessageIds(MailConnection $connection, array $senders): array;

    public function readMessage(MailConnection $connection, string $messageId): GmailMessage;

    /** @return array{history_id: string, expires_at: int} */
    public function watch(MailConnection $connection, string $topic): array;

    public function stop(MailConnection $connection): void;
}
