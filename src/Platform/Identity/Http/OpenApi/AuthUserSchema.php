<?php

namespace Platform\Identity\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'AuthUser',
    title: 'Usuario autenticado',
    description: 'Entidad con la información pública del usuario autenticado devuelta por la API.',
    type: 'object',
    required: ['id', 'name', 'email', 'status', 'role'],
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
    ]
)]
class AuthUserSchema {}
