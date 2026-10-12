<?php

namespace Platform\Identity\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ChangeUserRoleRequest',
    title: 'Cambio de rol de una cuenta',
    type: 'object',
    required: ['role'],
    properties: [
        new OA\Property(property: 'role', type: 'string', enum: ['admin', 'user']),
    ]
)]
class ChangeUserRoleRequestSchema {}
