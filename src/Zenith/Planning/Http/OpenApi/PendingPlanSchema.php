<?php

namespace Zenith\Planning\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'ZenithPendingPlan', type: 'object', required: ['effective_from', 'weeks_count', 'start_date', 'manual_active_week', 'weeks', 'deload_weeks', 'active_week_index', 'updated_at'], properties: [
    new OA\Property(property: 'effective_from', type: 'string', format: 'date', description: 'Lunes en que sustituye al plan vigente.'),
    new OA\Property(property: 'weeks_count', type: 'integer'),
    new OA\Property(property: 'start_date', type: 'string', format: 'date'),
    new OA\Property(property: 'manual_active_week', type: 'integer', nullable: true),
    new OA\Property(property: 'weeks', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithPlanWeek')),
    new OA\Property(property: 'deload_weeks', type: 'array', items: new OA\Items(type: 'integer', minimum: 0)),
    new OA\Property(property: 'active_week_index', type: 'integer'),
    new OA\Property(property: 'updated_at', type: 'string', format: 'date-time'),
])]
class PendingPlanSchema {}
