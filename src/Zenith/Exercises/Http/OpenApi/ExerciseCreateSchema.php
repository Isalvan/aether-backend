<?php

namespace Zenith\Exercises\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithExerciseCreate', type: 'object',
    required: ['name', 'muscle_code', 'equipment_code'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid', description: 'Opcional: id generado en la app. Reintentar con el mismo id devuelve lo ya creado; un id de otra cuenta o borrado responde 409.'),
        new OA\Property(property: 'rest', ref: '#/components/schemas/ZenithRest', nullable: true),
        new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 100),
        new OA\Property(property: 'muscle_code', type: 'string', enum: ['chest', 'back', 'legs', 'shoulders', 'arms', 'core', 'other']),
        new OA\Property(property: 'equipment_code', type: 'string', enum: ['barbell', 'dumbbell', 'cable', 'machine', 'bodyweight', 'other']),
    ],
)]
class ExerciseCreateSchema {}
