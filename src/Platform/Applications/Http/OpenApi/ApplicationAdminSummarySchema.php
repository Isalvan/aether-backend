<?php

namespace Platform\Applications\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ApplicationAdminSummary',
    title: 'Resumen del catálogo para administración',
    type: 'object',
    required: ['id', 'key', 'name', 'status', 'availability', 'is_mandatory'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'key', type: 'string', pattern: '^[a-z][a-z0-9-]{1,31}$'),
        new OA\Property(property: 'name', type: 'string', maxLength: 100),
        new OA\Property(property: 'status', type: 'string', enum: ['active', 'development', 'disabled'], default: 'development'),
        new OA\Property(property: 'availability', type: 'string', enum: ['everyone', 'restricted'], default: 'restricted'),
        new OA\Property(property: 'is_mandatory', type: 'boolean', default: false),
    ]
)]
class ApplicationAdminSummarySchema {}
