<?php

namespace Zenith\Planning\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'ZenithPlanWeekInput', type: 'object', description: '0 domingo a 6 sábado. Solo estas claves; ausente o nula es descanso. UUID de rutina propia no eliminada.', properties: [
    new OA\Property(property: '0', type: 'string', format: 'uuid', nullable: true),
    new OA\Property(property: '1', type: 'string', format: 'uuid', nullable: true),
    new OA\Property(property: '2', type: 'string', format: 'uuid', nullable: true),
    new OA\Property(property: '3', type: 'string', format: 'uuid', nullable: true),
    new OA\Property(property: '4', type: 'string', format: 'uuid', nullable: true),
    new OA\Property(property: '5', type: 'string', format: 'uuid', nullable: true),
    new OA\Property(property: '6', type: 'string', format: 'uuid', nullable: true),
], additionalProperties: false)]
class PlanWeekInputSchema {}
