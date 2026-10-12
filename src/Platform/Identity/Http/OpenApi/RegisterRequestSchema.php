<?php

namespace Platform\Identity\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'RegisterRequest',
    title: 'Cuerpo de registro',
    description: 'Datos necesarios para registrar un nuevo usuario mediante invitación previa.',
    type: 'object',
    required: ['name', 'email', 'password', 'invitation_token'],
    properties: [
        new OA\Property(
            property: 'name',
            type: 'string',
            maxLength: 255,
            description: 'Nombre completo del usuario',
            example: 'Usuario Ejemplo'
        ),
        new OA\Property(
            property: 'email',
            type: 'string',
            format: 'email',
            maxLength: 255,
            description: 'Dirección de correo electrónico asociada a la invitación',
            example: 'correo@ejemplo.com'
        ),
        new OA\Property(
            property: 'password',
            type: 'string',
            format: 'password',
            minLength: 12,
            maxLength: 255,
            description: 'Contraseña de la cuenta (longitud mínima de 12 caracteres)',
            example: 'contrasena-segura-12'
        ),
        new OA\Property(
            property: 'invitation_token',
            type: 'string',
            minLength: 32,
            maxLength: 255,
            description: 'Token de un solo uso emitido en la invitación (mínimo 32 caracteres)',
            example: 'abcdef0123456789abcdef0123456789'
        ),
    ],
    example: [
        'name' => 'Usuario Ejemplo',
        'email' => 'correo@ejemplo.com',
        'password' => 'contrasena-segura-12',
        'invitation_token' => 'abcdef0123456789abcdef0123456789',
    ]
)]
class RegisterRequestSchema {}
