<?php

namespace Platform\Identity\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'AccountIdentityListResponse',
    title: 'Identidades de la cuenta',
    type: 'object',
    required: ['data'],
    properties: [
        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/AccountIdentity')),
    ],
)]
class AccountIdentityListResponseSchema {}
