<?php

namespace Zenith\Workouts\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithWorkoutExerciseInput', type: 'object',
    required: ['exercise_id', 'sets'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid', description: 'Opcional; conserva instantánea y vínculo con rutina.'),
        new OA\Property(property: 'exercise_id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'notes', type: 'string', nullable: true, maxLength: 1000),
        new OA\Property(property: 'sets', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithWorkoutSetInput'), description: 'Orden determina posición; límite max_sets_per_exercise.'),
    ],
)]
class WorkoutExerciseInputSchema {}
