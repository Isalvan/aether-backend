<?php

namespace Platform\Identity\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'AdminUser',
    title: 'Usuario en administración',
    type: 'object',
    required: ['id', 'name', 'email', 'status', 'role', 'last_login_at', 'created_at', 'deleted_at'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid', description: 'Identificador UUIDv7'),
        new OA\Property(property: 'name', type: 'string', description: 'Nombre del usuario'),
        new OA\Property(property: 'email', type: 'string', format: 'email', description: 'Correo electrónico normalizado'),
        new OA\Property(property: 'status', type: 'string', enum: ['active', 'disabled', 'deleted']),
        new OA\Property(property: 'role', type: 'string', enum: ['admin', 'user']),
        new OA\Property(property: 'last_login_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'deleted_at', type: 'string', format: 'date-time', nullable: true),
    ]
)]
class AdminUserSchema {}
