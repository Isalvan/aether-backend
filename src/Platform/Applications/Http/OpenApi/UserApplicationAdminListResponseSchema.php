<?php

namespace Platform\Applications\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'UserApplicationAdminListResponse',
    title: 'Catálogo completo para una cuenta',
    type: 'object',
    required: ['data'],
    properties: [
        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/UserApplicationAdminView')),
    ]
)]
class UserApplicationAdminListResponseSchema {}
