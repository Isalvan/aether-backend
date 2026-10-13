<?php

namespace Zenith\Workouts\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithWorkoutReplace', type: 'object',
    required: ['name', 'exercises', 'version'],
    properties: [
        new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 200),
        new OA\Property(property: 'notes', type: 'string', nullable: true, maxLength: 5000),
        new OA\Property(property: 'started_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'exercises', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithWorkoutExerciseInput'), description: 'Documento completo; ausentes se borran; orden determina posición y límite max_exercises_per_workout.'),
        new OA\Property(property: 'version', type: 'integer', minimum: 1),
    ],
)]
class WorkoutReplaceSchema {}
