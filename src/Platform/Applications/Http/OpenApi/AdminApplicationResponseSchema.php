<?php

namespace Platform\Applications\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'AdminApplicationResponse',
    title: 'Aplicación del catálogo',
    type: 'object',
    required: ['application'],
    properties: [
        new OA\Property(property: 'application', ref: '#/components/schemas/AdminApplication'),
    ]
)]
class AdminApplicationResponseSchema {}
