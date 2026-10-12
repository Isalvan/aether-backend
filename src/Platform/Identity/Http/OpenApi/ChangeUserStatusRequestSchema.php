<?php

namespace Platform\Identity\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ChangeUserStatusRequest',
    title: 'Cambio de estado de una cuenta',
    type: 'object',
    required: ['status'],
    properties: [
        new OA\Property(property: 'status', type: 'string', enum: ['active', 'disabled']),
    ]
)]
class ChangeUserStatusRequestSchema {}
