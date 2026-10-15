<?php

namespace Zenith\Workouts\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithWorkoutPersonalBest', type: 'object',
    required: ['exercise_id', 'name', 'kind', 'value_kg', 'previous_value_kg'],
    properties: [
        new OA\Property(property: 'exercise_id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'name', type: 'string'),
        new OA\Property(property: 'kind', type: 'string', enum: ['max_weight', 'estimated_1rm']),
        new OA\Property(property: 'value_kg', type: 'number'),
        new OA\Property(property: 'previous_value_kg', type: 'number', nullable: true),
    ],
)]
class WorkoutPersonalBestSchema {}
