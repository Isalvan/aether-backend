<?php

namespace Zenith\Routines\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithRoutineSummary', type: 'object',
    required: ['id', 'name', 'notes', 'is_active', 'version', 'created_at', 'updated_at', 'slots_count', 'sets_count'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'name', type: 'string', maxLength: 160),
        new OA\Property(property: 'notes', type: 'string', nullable: true),
        new OA\Property(property: 'is_active', type: 'boolean'),
        new OA\Property(property: 'version', type: 'integer', minimum: 1),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', readOnly: true),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time', readOnly: true),
        new OA\Property(property: 'slots_count', type: 'integer'),
        new OA\Property(property: 'sets_count', type: 'integer'),
    ],
)]
class RoutineSummarySchema {}
