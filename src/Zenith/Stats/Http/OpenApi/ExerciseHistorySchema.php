<?php

namespace Zenith\Stats\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithExerciseHistory', type: 'object',
    required: ['workout_id', 'local_date', 'sets', 'volume_kg', 'best_set'],
    properties: [
        new OA\Property(property: 'workout_id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'local_date', type: 'string', format: 'date'),
        new OA\Property(property: 'sets', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithWorkoutSet')),
        new OA\Property(property: 'volume_kg', type: 'number'),
        new OA\Property(property: 'best_set', type: 'object', nullable: true, properties: [new OA\Property(property: 'weight_kg', type: 'number'), new OA\Property(property: 'reps', type: 'integer'), new OA\Property(property: 'estimated_1rm_kg', type: 'number')]),
    ],
)]
class ExerciseHistorySchema {}
