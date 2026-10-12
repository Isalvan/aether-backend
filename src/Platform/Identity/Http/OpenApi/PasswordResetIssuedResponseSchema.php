<?php

namespace Platform\Identity\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'PasswordResetIssuedResponse',
    title: 'Restablecimiento emitido por administrador',
    type: 'object',
    required: ['token', 'expires_at'],
    properties: [
        new OA\Property(property: 'token', type: 'string', description: 'Token en claro; solo se devuelve al emitirlo'),
        new OA\Property(property: 'expires_at', type: 'string', format: 'date-time', description: 'Caducidad UTC en formato ISO 8601'),
    ],
)]
class PasswordResetIssuedResponseSchema {}
