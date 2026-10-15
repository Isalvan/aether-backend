<?php

namespace Zenith\Workouts\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithWorkoutExercise', type: 'object',
    required: ['id', 'position', 'exercise_id', 'routine_slot_id', 'name', 'muscle_code', 'equipment_code', 'notes', 'sets'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'position', type: 'integer'),
        new OA\Property(property: 'exercise_id', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'routine_slot_id', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'name', type: 'string'),
        new OA\Property(property: 'muscle_code', type: 'string'),
        new OA\Property(property: 'equipment_code', type: 'string'),
        new OA\Property(property: 'notes', type: 'string', nullable: true),
        new OA\Property(property: 'sets', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithWorkoutSet')),
    ],
)]
class WorkoutExerciseSchema {}
