<?php

namespace Zenith\Planning\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'ZenithPlanTemplateInput', type: 'object', required: ['name', 'weeks_count', 'weeks'], properties: [
    new OA\Property(property: 'id', type: 'string', format: 'uuid', description: 'Opcional: id generado en la app. Reintentar con el mismo id devuelve lo ya creado; un id de otra cuenta o borrado responde 409.'),
    new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 160),
    new OA\Property(property: 'weeks_count', type: 'integer', minimum: 1, maximum: 12),
    new OA\Property(property: 'deload_weeks', type: 'array', items: new OA\Items(type: 'integer', minimum: 0), description: 'Ausente conserva las que sigan dentro del ciclo.'),
    new OA\Property(property: 'weeks', type: 'array', description: 'Exactamente weeks_count objetos; respeta max_schedule_weeks.', items: new OA\Items(ref: '#/components/schemas/ZenithPlanWeekInput')),
])]
class PlanTemplateInputSchema {}
