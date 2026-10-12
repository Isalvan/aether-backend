<?php

namespace Platform\Identity\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'LoginRequest',
    title: 'Cuerpo de login',
    description: 'Credenciales necesarias para autenticar a un usuario con cuenta activa.',
    type: 'object',
    required: ['email', 'password'],
    properties: [
        new OA\Property(
            property: 'email',
            type: 'string',
            format: 'email',
            maxLength: 255,
            description: 'Correo electrónico de la cuenta activa',
            example: 'correo@ejemplo.com'
        ),
        new OA\Property(
            property: 'password',
            type: 'string',
            format: 'password',
            description: 'Contraseña de la cuenta',
            example: 'contrasena-segura-12'
        ),
    ],
    example: [
        'email' => 'correo@ejemplo.com',
        'password' => 'contrasena-segura-12',
    ]
)]
class LoginRequestSchema {}
