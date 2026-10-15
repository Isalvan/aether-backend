<?php

namespace Zenith\Planning\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'ZenithPlan', type: 'object', required: ['weeks_count', 'start_date', 'manual_active_week', 'weeks', 'active_week_index', 'updated_at'], properties: [
    new OA\Property(property: 'weeks_count', type: 'integer'),
    new OA\Property(property: 'start_date', type: 'string', format: 'date'),
    new OA\Property(property: 'manual_active_week', type: 'integer', nullable: true),
    new OA\Property(property: 'weeks', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithPlanWeek')),
    new OA\Property(property: 'active_week_index', type: 'integer', description: 'Manual o semanas desde el lunes de inicio módulo weeks_count; antes de inicio es cero.'),
    new OA\Property(property: 'updated_at', type: 'string', format: 'date-time', nullable: true),
])]
class PlanSchema {}
