<?php

namespace Platform\Identity\Actions;

use Illuminate\Support\Str;

class GenerateInvitationToken
{
    /**
     * Genera un token criptográficamente seguro de 32 bytes y su hash SHA-256.
     *
     * @return array{token: string, hash: string}
     */
    public function execute(): array
    {
        // Token seguro de 32 bytes (64 caracteres hexadecimales)
        $token = Str::random(64);
        $hash = hash('sha256', $token);

        return [
            'token' => $token,
            'hash' => $hash,
        ];
    }
}
