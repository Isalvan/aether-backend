<?php

namespace Platform\Identity\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'CompletePasswordResetRequest',
    title: 'Restablecimiento de contraseña',
    type: 'object',
    required: ['email', 'token', 'password', 'password_confirmation'],
    properties: [
        new OA\Property(property: 'email', type: 'string', format: 'email', maxLength: 255, description: 'Correo de la cuenta'),
        new OA\Property(property: 'token', type: 'string', maxLength: 255, description: 'Token emitido por un administrador, válido y de un solo uso'),
        new OA\Property(property: 'password', type: 'string', format: 'password', minLength: 12, maxLength: 255, description: 'Nueva contraseña'),
        new OA\Property(property: 'password_confirmation', type: 'string', format: 'password', description: 'Debe coincidir con la nueva contraseña'),
    ],
)]
class CompletePasswordResetRequestSchema {}
