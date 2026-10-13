<?php

namespace Zenith\PersonalBests\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithPersonalBest', type: 'object',
    required: ['exercise', 'max_weight_kg', 'max_weight_reps', 'max_weight_date', 'max_estimated_1rm_kg', 'max_estimated_1rm_date', 'calculated_at'],
    properties: [
        new OA\Property(property: 'exercise', ref: '#/components/schemas/ZenithExerciseCompact'),
        new OA\Property(property: 'max_weight_kg', type: 'number'),
        new OA\Property(property: 'max_weight_reps', type: 'integer'),
        new OA\Property(property: 'max_weight_date', type: 'string', format: 'date'),
        new OA\Property(property: 'max_estimated_1rm_kg', type: 'number'),
        new OA\Property(property: 'max_estimated_1rm_date', type: 'string', format: 'date'),
        new OA\Property(property: 'calculated_at', type: 'string', format: 'date-time'),
    ],
)]
class PersonalBestSchema {}
