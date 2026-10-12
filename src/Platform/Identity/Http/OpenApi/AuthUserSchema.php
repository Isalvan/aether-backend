<?php

namespace Platform\Identity\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'AuthUser',
    title: 'Usuario autenticado',
    description: 'Entidad con la información pública del usuario autenticado devuelta por la API.',
    type: 'object',
    required: ['id', 'name', 'email', 'status', 'role', 'has_password', 'google_linked', 'preferences'],
    properties: [
        new OA\Property(
            property: 'id',
            type: 'string',
            format: 'uuid',
            description: 'Identificador único UUIDv7 del usuario',
            example: '01923f2b-8a70-71e3-bb39-6593a6e902cf'
        ),
        new OA\Property(
            property: 'name',
            type: 'string',
            description: 'Nombre completo del usuario',
            example: 'Usuario Ejemplo'
        ),
        new OA\Property(
            property: 'email',
            type: 'string',
            format: 'email',
            description: 'Dirección de correo electrónico normalizada',
            example: 'correo@ejemplo.com'
        ),
        new OA\Property(
            property: 'status',
            type: 'string',
            description: 'Estado de la cuenta de usuario',
            enum: ['active', 'disabled', 'deleted'],
            example: 'active'
        ),
        new OA\Property(
            property: 'role',
            type: 'string',
            description: 'Rol del usuario en la plataforma',
            enum: ['user', 'admin'],
            example: 'user'
        ),
        new OA\Property(
            property: 'has_password',
            type: 'boolean',
            description: 'Indica si la cuenta tiene contraseña local establecida',
            example: true
        ),
        new OA\Property(
            property: 'google_linked',
            type: 'boolean',
            description: 'Indica si la cuenta tiene una identidad de Google vinculada',
            example: false
        ),
        new OA\Property(property: 'preferences', ref: '#/components/schemas/AccountPreferences'),
    ]
)]
class AuthUserSchema {}
