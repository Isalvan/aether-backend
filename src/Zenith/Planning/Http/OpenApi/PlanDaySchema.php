<?php

namespace Zenith\Planning\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'ZenithPlanDay', type: 'object', required: ['date', 'day_of_week', 'active_week_index', 'routine', 'completed'], properties: [
    new OA\Property(property: 'date', type: 'string', format: 'date'),
    new OA\Property(property: 'day_of_week', type: 'integer', minimum: 0, maximum: 6),
    new OA\Property(property: 'active_week_index', type: 'integer'),
    new OA\Property(property: 'routine', ref: '#/components/schemas/ZenithPlanRoutine', nullable: true),
    new OA\Property(property: 'completed', type: 'boolean', description: 'Existe fuerza completada con esa local_date.'),
])]
class PlanDaySchema {}
