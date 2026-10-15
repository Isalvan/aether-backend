<?php

namespace Zenith\Workouts\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithWorkoutComplete', type: 'object',
    required: ['version'],
    properties: [
        new OA\Property(property: 'version', type: 'integer', minimum: 1),
        new OA\Property(property: 'completed_at', type: 'string', format: 'date-time'),
    ],
)]
class WorkoutCompleteSchema {}
