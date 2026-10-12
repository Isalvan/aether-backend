<?php

namespace Platform\Applications\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ApplicationUserAccessResponse',
    title: 'Concesión explícita',
    type: 'object',
    required: ['access'],
    properties: [
        new OA\Property(property: 'access', ref: '#/components/schemas/ApplicationUserAccess'),
    ]
)]
class ApplicationUserAccessResponseSchema {}
