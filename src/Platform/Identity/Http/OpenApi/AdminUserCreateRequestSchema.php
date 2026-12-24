<?php

namespace Platform\Identity\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'AdminUserCreateRequest',
    title: 'Crear usuario',
    type: 'object',
    required: ['name', 'email', 'password'],
    properties: [
        new OA\Property(property: 'name', type: 'string', maxLength: 255),
        new OA\Property(property: 'email', type: 'string', format: 'email', maxLength: 255),
        new OA\Property(property: 'password', type: 'string', format: 'password', minLength: 12, maxLength: 255),
        new OA\Property(property: 'applications', description: 'Claves de aplicaciones del catálogo que se conceden y activan', type: 'array', items: new OA\Items(type: 'string'), maxItems: 20),
    ]
)]
class AdminUserCreateRequestSchema {}
