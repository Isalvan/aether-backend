<?php

namespace Zenith\Workouts\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithWorkoutConflict', type: 'object',
    required: ['message'],
    properties: [
        new OA\Property(property: 'message', type: 'string'),
        new OA\Property(property: 'data', type: 'object', properties: [new OA\Property(property: 'current_version', type: 'integer'), new OA\Property(property: 'workout_id', type: 'string', format: 'uuid')]),
    ],
    description: 'data.current_version en conflicto de versión; data.workout_id al iniciar con sesión en curso; otros conflictos solo message.',
)]
class WorkoutConflictSchema {}
