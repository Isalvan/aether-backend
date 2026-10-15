<?php

namespace Zenith\Shared\Exceptions;

use RuntimeException;

class ZenithException extends RuntimeException
{
    /** @param array<string, list<string>> $errors */
    public function __construct(string $message, public readonly int $status = 422, public readonly array $errors = [], public readonly ?int $currentVersion = null)
    {
        parent::__construct($message);
    }

    public static function invalid(string $field, string $message): self
    {
        return new self('Los datos proporcionados no son válidos.', errors: [$field => [$message]]);
    }
}
