<?php

namespace Zenith\Exercises\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithExerciseUpdate', type: 'object',
    description: 'Solo ejercicios propios; cambios parciales.',
    properties: [
        new OA\Property(property: 'rest', ref: '#/components/schemas/ZenithRest', nullable: true),
        new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 100),
        new OA\Property(property: 'muscle_code', type: 'string', enum: ['chest', 'back', 'legs', 'shoulders', 'arms', 'core', 'other']),
        new OA\Property(property: 'equipment_code', type: 'string', enum: ['barbell', 'dumbbell', 'cable', 'machine', 'bodyweight', 'other']),
        new OA\Property(property: 'is_active', type: 'boolean'),
    ],
)]
class ExerciseUpdateSchema {}
