<?php

namespace Platform\Identity\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ChangePasswordRequest',
    title: 'Cambio o establecimiento de contraseña',
    type: 'object',
    required: ['password', 'password_confirmation'],
    properties: [
        new OA\Property(property: 'current_password', type: 'string', format: 'password', description: 'Obligatoria y correcta si la cuenta ya tiene contraseña'),
        new OA\Property(property: 'password', type: 'string', format: 'password', minLength: 12, maxLength: 255, description: 'Nueva contraseña, distinta de la actual'),
        new OA\Property(property: 'password_confirmation', type: 'string', format: 'password', description: 'Debe coincidir con la nueva contraseña'),
    ],
)]
class ChangePasswordRequestSchema {}
