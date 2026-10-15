<?php

namespace Zenith\Streak\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'ZenithStreakWeek', type: 'object', required: ['week_start', 'training_days', 'protected_days', 'effective_target', 'needed', 'remaining_days', 'completed', 'bridge', 'alive', 'days'], properties: [
    new OA\Property(property: 'week_start', type: 'string', format: 'date'),
    new OA\Property(property: 'training_days', type: 'integer'),
    new OA\Property(property: 'protected_days', type: 'integer'),
    new OA\Property(property: 'effective_target', type: 'integer'),
    new OA\Property(property: 'needed', type: 'integer'),
    new OA\Property(property: 'remaining_days', type: 'integer', description: 'Cuenta hoy salvo si ya está entrenado o protegido.'),
    new OA\Property(property: 'completed', type: 'boolean'),
    new OA\Property(property: 'bridge', type: 'boolean'),
    new OA\Property(property: 'alive', type: 'boolean'),
    new OA\Property(property: 'days', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithStreakDay')),
])]
class StreakWeekSchema {}
