<?php

namespace Flowt\Banks\Exceptions;

use RuntimeException;

class BankException extends RuntimeException
{
    /** @param array<string, list<string>> $errors */
    public function __construct(string $message, public readonly int $status = 422, public readonly array $errors = [])
    {
        parent::__construct($message);
    }

    public static function field(string $field, string $message): self
    {
        return new self($message, 422, [$field => [$message]]);
    }
}
