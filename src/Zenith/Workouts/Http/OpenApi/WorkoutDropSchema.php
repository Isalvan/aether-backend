<?php

namespace Zenith\Workouts\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithWorkoutDrop', type: 'object',
    required: ['id', 'position', 'weight_kg', 'reps', 'rpe', 'target_rpe'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'position', type: 'integer', minimum: 0),
        new OA\Property(property: 'weight_kg', type: 'number', nullable: true, minimum: 0, maximum: 9999.99),
        new OA\Property(property: 'reps', type: 'integer', nullable: true, minimum: 0, maximum: 1000),
        new OA\Property(property: 'rpe', type: 'number', nullable: true, minimum: 0, maximum: 10),
        new OA\Property(property: 'target_rpe', type: 'number', nullable: true, minimum: 0, maximum: 10),
    ],
)]
class WorkoutDropSchema {}
