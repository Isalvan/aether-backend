<?php

namespace Zenith\Routines\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithRoutine', type: 'object',
    required: ['id', 'name', 'notes', 'rest', 'is_active', 'version', 'created_at', 'updated_at', 'slots'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'name', type: 'string', maxLength: 160),
        new OA\Property(property: 'rest', ref: '#/components/schemas/ZenithRest', nullable: true),
        new OA\Property(property: 'notes', type: 'string', nullable: true),
        new OA\Property(property: 'is_active', type: 'boolean'),
        new OA\Property(property: 'version', type: 'integer', minimum: 1),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', readOnly: true),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time', readOnly: true),
        new OA\Property(property: 'slots', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithRoutineSlot')),
    ],
)]
class RoutineSchema {}
