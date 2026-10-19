<?php

namespace Flowt\Mail;

use Carbon\CarbonImmutable;

readonly class GmailMessage
{
    public function __construct(
        public string $id,
        public ?string $threadId,
        public string $sender,
        public string $subject,
        public CarbonImmutable $receivedAt,
        public string $body,
        public bool $authenticated = false,
    ) {}
}
