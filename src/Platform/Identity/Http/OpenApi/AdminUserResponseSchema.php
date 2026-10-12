<?php

namespace Platform\Identity\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'AdminUserResponse',
    title: 'Respuesta administrativa con usuario',
    type: 'object',
    required: ['user'],
    properties: [
        new OA\Property(property: 'user', ref: '#/components/schemas/AdminUser'),
    ]
)]
class AdminUserResponseSchema {}
