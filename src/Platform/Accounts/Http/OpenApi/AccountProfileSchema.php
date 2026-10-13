<?php

namespace Platform\Accounts\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'AccountProfile', type: 'object', required: ['id', 'name', 'email', 'avatar_url', 'created_at'], properties: [
    new OA\Property(property: 'id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'name', type: 'string', maxLength: 120),
    new OA\Property(property: 'email', type: 'string', format: 'email'),
    new OA\Property(property: 'avatar_url', type: 'string', nullable: true),
    new OA\Property(property: 'created_at', type: 'string', format: 'date-time', nullable: true),
])]
class AccountProfileSchema {}
