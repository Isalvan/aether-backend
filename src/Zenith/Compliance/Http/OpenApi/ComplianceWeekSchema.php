<?php

namespace Zenith\Compliance\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'ZenithComplianceWeek', type: 'object', required: ['week_start', 'goal', 'protected_days', 'effective_target', 'training_days', 'shortfall', 'status', 'evaluated_at'], properties: [
    new OA\Property(property: 'week_start', type: 'string', format: 'date', description: 'Lunes local de la cuenta'),
    new OA\Property(property: 'goal', type: 'integer', minimum: 0, maximum: 7, description: 'Días del plan activo para el lunes local de la semana. Se conserva la instantánea anterior a cambios del plan; sin instantánea se usa el plan vigente. Sin plan o sin días: 0.'),
    new OA\Property(property: 'protected_days', type: 'integer', description: 'Días justificados sin entrenamiento completado'),
    new OA\Property(property: 'effective_target', type: 'integer'),
    new OA\Property(property: 'training_days', type: 'integer', description: 'Días distintos con fuerza completados por local_date'),
    new OA\Property(property: 'shortfall', type: 'integer', description: 'Déficit inevitable considerando días libres que aún no han vencido; cada día vence a las 23:59:59 locales del siguiente'),
    new OA\Property(property: 'status', type: 'string', enum: ['in_progress', 'met', 'shortfall', 'protected']),
    new OA\Property(property: 'evaluated_at', type: 'string', format: 'date-time'),
])]
class ComplianceWeekSchema {}
