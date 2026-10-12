<?php

namespace Platform\Applications\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'UserApplicationResponse',
    title: 'Activación personal',
    type: 'object',
    required: ['application'],
    properties: [
        new OA\Property(property: 'application', ref: '#/components/schemas/UserApplicationView'),
    ]
)]
class UserApplicationResponseSchema {}
