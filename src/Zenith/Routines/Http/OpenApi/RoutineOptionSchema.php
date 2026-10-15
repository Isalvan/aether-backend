<?php

namespace Zenith\Routines\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithRoutineOption', type: 'object',
    required: ['id', 'position', 'exercise'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'position', type: 'integer', minimum: 0, maximum: 4, readOnly: true),
        new OA\Property(property: 'exercise', ref: '#/components/schemas/ZenithExerciseCompact'),
    ],
)]
class RoutineOptionSchema {}
