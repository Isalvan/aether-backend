<?php

namespace Zenith\Planning\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'ZenithPlanTemplate', type: 'object', required: ['id', 'name', 'weeks_count', 'assigned_days_count', 'weeks', 'created_at', 'updated_at'], properties: [
    new OA\Property(property: 'id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'name', type: 'string'),
    new OA\Property(property: 'weeks_count', type: 'integer'),
    new OA\Property(property: 'assigned_days_count', type: 'integer'),
    new OA\Property(property: 'deload_weeks', type: 'array', items: new OA\Items(type: 'integer', minimum: 0), description: 'Índices (desde 0) de las semanas de descarga, ascendentes.'),
    new OA\Property(property: 'weeks', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithPlanWeek')),
    new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
    new OA\Property(property: 'updated_at', type: 'string', format: 'date-time'),
])]
class PlanTemplateSchema {}
