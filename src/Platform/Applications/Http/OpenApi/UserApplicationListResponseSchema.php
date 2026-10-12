<?php

namespace Platform\Applications\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'UserApplicationListResponse',
    title: 'Aplicaciones disponibles',
    type: 'object',
    required: ['data'],
    properties: [
        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/UserApplicationView')),
    ]
)]
class UserApplicationListResponseSchema {}
