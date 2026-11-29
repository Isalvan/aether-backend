<?php

namespace Zenith\Planning\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'ZenithPlanVersion', type: 'object', required: ['effective_from', 'weeks_count', 'start_date', 'manual_active_week', 'weeks', 'deload_weeks', 'created_at'], description: 'Plan que rige desde effective_from hasta la versión siguiente. La primera edición guarda el plan anterior con effective_from 1970-01-05.', properties: [
    new OA\Property(property: 'effective_from', type: 'string', format: 'date'),
    new OA\Property(property: 'weeks_count', type: 'integer'),
    new OA\Property(property: 'start_date', type: 'string', format: 'date'),
    new OA\Property(property: 'manual_active_week', type: 'integer', nullable: true),
    new OA\Property(property: 'weeks', type: 'array', description: 'Objetos con claves 0 (domingo) a 6: id de rutina o null. Una rutina borrada conserva su id; la importación conserva el id de Firestore de las rutinas no importadas.', items: new OA\Items(type: 'object', additionalProperties: new OA\AdditionalProperties(type: 'string', nullable: true))),
    new OA\Property(property: 'deload_weeks', type: 'array', items: new OA\Items(type: 'integer', minimum: 0)),
    new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
])]
class PlanVersionSchema {}
