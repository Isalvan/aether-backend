<?php

namespace Zenith\Routines\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithRoutineSet', type: 'object',
    required: ['id', 'position', 'set_type', 'set_kind', 'planned_drops', 'target_weight_kg', 'target_reps', 'target_rpe', 'rest_seconds'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'position', type: 'integer', minimum: 0, readOnly: true),
        new OA\Property(property: 'set_type', type: 'string', enum: ['W', 'R', 'F'], default: 'R'),
        new OA\Property(property: 'set_kind', type: 'string', enum: ['normal', 'dropset'], default: 'normal'),
        new OA\Property(property: 'planned_drops', type: 'integer', minimum: 0, maximum: 14, default: 0, description: 'Solo dropset admite descensos; dropset no admite W. Límite configurable.'),
        new OA\Property(property: 'target_weight_kg', type: 'number', nullable: true, minimum: 0, maximum: 99999.99),
        new OA\Property(property: 'target_reps', type: 'integer', nullable: true, minimum: 1, maximum: 32767),
        new OA\Property(property: 'target_rpe', type: 'number', nullable: true, minimum: 1, maximum: 10),
        new OA\Property(property: 'rest_seconds', type: 'integer', nullable: true, minimum: 0, maximum: 3600),
    ],
)]
class RoutineSetSchema {}
