<?php

namespace Zenith\Exercises\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithExerciseCompact', type: 'object',
    required: ['id', 'name', 'muscle_code', 'equipment_code', 'is_system', 'is_active'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'name', type: 'string'),
        new OA\Property(property: 'muscle_code', type: 'string', enum: ['chest', 'back', 'legs', 'shoulders', 'arms', 'core', 'other']),
        new OA\Property(property: 'equipment_code', type: 'string', enum: ['barbell', 'dumbbell', 'cable', 'machine', 'bodyweight', 'other']),
        new OA\Property(property: 'is_system', type: 'boolean'),
        new OA\Property(property: 'is_active', type: 'boolean'),
    ],
)]
class ExerciseCompactSchema {}
