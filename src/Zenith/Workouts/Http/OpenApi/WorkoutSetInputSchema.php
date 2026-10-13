<?php

namespace Zenith\Workouts\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithWorkoutSetInput', type: 'object',
    required: ['set_type', 'set_kind'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid', description: 'Opcional; debe pertenecer al ejercicio.'),
        new OA\Property(property: 'set_type', type: 'string', enum: ['W', 'R', 'F']),
        new OA\Property(property: 'set_kind', type: 'string', enum: ['normal', 'dropset'], description: 'Una dropset no puede ser W. Una normal no admite descensos.'),
        new OA\Property(property: 'weight_kg', type: 'number', nullable: true, minimum: 0, maximum: 9999.99),
        new OA\Property(property: 'reps', type: 'integer', nullable: true, minimum: 0, maximum: 1000),
        new OA\Property(property: 'rpe', type: 'number', nullable: true, minimum: 0, maximum: 10),
        new OA\Property(property: 'target_rpe', type: 'number', nullable: true, minimum: 0, maximum: 10),
        new OA\Property(property: 'completed_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'drops', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithWorkoutDropInput'), description: 'Orden determina posición; límite max_drops_per_set.'),
    ],
)]
class WorkoutSetInputSchema {}
