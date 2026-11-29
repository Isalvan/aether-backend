<?php

namespace Zenith\Exercises\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithExercise', type: 'object',
    required: ['id', 'name', 'muscle_code', 'equipment_code', 'is_system', 'is_active', 'system_key', 'rest', 'created_at', 'updated_at'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'name', type: 'string'),
        new OA\Property(property: 'muscle_code', type: 'string', enum: ['chest', 'back', 'legs', 'shoulders', 'arms', 'core', 'other']),
        new OA\Property(property: 'equipment_code', type: 'string', enum: ['barbell', 'dumbbell', 'cable', 'machine', 'bodyweight', 'other']),
        new OA\Property(property: 'is_system', type: 'boolean'),
        new OA\Property(property: 'is_active', type: 'boolean'),
        new OA\Property(property: 'system_key', type: 'string', nullable: true, readOnly: true),
        new OA\Property(property: 'rest', ref: '#/components/schemas/ZenithRest', nullable: true),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', readOnly: true),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time', readOnly: true),
    ],
)]
class ExerciseSchema {}
