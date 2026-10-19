<?php

namespace Flowt\Mail;

readonly class PubSubMessage
{
    public function __construct(public string $ackId, public string $data) {}
}
