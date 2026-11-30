<?php

namespace Platform\Mcp\OAuth;

use RuntimeException;

/** Error OAuth (RFC 6749). Con $redirect, el error vuelve al cliente por su dirección de retorno. */
class OAuthError extends RuntimeException
{
    public function __construct(public readonly string $error, string $description, public readonly int $status = 400, public readonly ?string $redirect = null)
    {
        parent::__construct($description);
    }

    /** @return array<string, string> */
    public function payload(): array
    {
        return ['error' => $this->error, 'error_description' => $this->getMessage()];
    }
}
