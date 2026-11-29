<?php

namespace Zenith\Planning\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'ZenithPlanInput', type: 'object', required: ['weeks_count', 'weeks'], properties: [
    new OA\Property(property: 'weeks_count', type: 'integer', minimum: 1, maximum: 12, description: 'Máximo configurable por max_schedule_weeks.'),
    new OA\Property(property: 'start_date', type: 'string', format: 'date', description: 'Por defecto conserva la fecha del plan o usa hoy local.'),
    new OA\Property(property: 'manual_active_week', type: 'integer', minimum: 0, nullable: true, description: 'Menor que weeks_count; ausente o nulo activa la rotación automática.'),
    new OA\Property(property: 'deload_weeks', type: 'array', items: new OA\Items(type: 'integer', minimum: 0), description: 'Semanas de descarga (menores que weeks_count, sin repetir). Ausente conserva las que sigan dentro del ciclo.'),
    new OA\Property(property: 'effective_from', type: 'string', format: 'date', nullable: true, description: 'Lunes desde el que rige. Ausente, nulo o ya llegado: desde el lunes de esta semana. Futuro: queda pendiente y el plan vigente no cambia. Cada cambio guarda su versión.'),
    new OA\Property(property: 'weeks', type: 'array', description: 'Exactamente weeks_count objetos.', items: new OA\Items(ref: '#/components/schemas/ZenithPlanWeekInput')),
])]
class PlanInputSchema {}
