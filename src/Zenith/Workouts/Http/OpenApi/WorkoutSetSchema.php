<?php

namespace Zenith\Workouts\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithWorkoutSet', type: 'object',
    required: ['id', 'position', 'set_type', 'set_kind', 'weight_kg', 'reps', 'rpe', 'target_rpe', 'completed_at', 'routine_set_id', 'drops'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'position', type: 'integer'),
        new OA\Property(property: 'set_type', type: 'string', enum: ['W', 'R', 'F']),
        new OA\Property(property: 'set_kind', type: 'string', enum: ['normal', 'dropset'], description: 'Una dropset no puede ser W. Una normal no admite descensos.'),
        new OA\Property(property: 'weight_kg', type: 'number', nullable: true, minimum: 0, maximum: 9999.99),
        new OA\Property(property: 'reps', type: 'integer', nullable: true, minimum: 0, maximum: 1000),
        new OA\Property(property: 'rpe', type: 'number', nullable: true, minimum: 0, maximum: 10),
        new OA\Property(property: 'target_rpe', type: 'number', nullable: true, minimum: 0, maximum: 10),
        new OA\Property(property: 'completed_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'routine_set_id', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'drops', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithWorkoutDrop')),
    ],
)]
class WorkoutSetSchema {}
