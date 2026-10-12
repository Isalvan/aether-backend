<?php

namespace Platform\Applications\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ApplicationAccessUser',
    title: 'Identidad administrativa del usuario',
    type: 'object',
    required: ['id', 'name', 'email', 'status'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'name', type: 'string'),
        new OA\Property(property: 'email', type: 'string', format: 'email'),
        new OA\Property(property: 'status', type: 'string', enum: ['active', 'disabled', 'deleted']),
    ]
)]
class ApplicationAccessUserSchema {}
