<?php

namespace Zenith\Routines\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithRoutineReplace', type: 'object',
    required: ['name', 'slots', 'version'],
    properties: [
        new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 160),
        new OA\Property(property: 'rest', ref: '#/components/schemas/ZenithRest', nullable: true),
        new OA\Property(property: 'notes', type: 'string', nullable: true, maxLength: 2000),
        new OA\Property(property: 'version', type: 'integer'),
        new OA\Property(property: 'slots', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithRoutineSlotReplace'), maxItems: 50, description: 'Orden determina posición; límite configurable.'),
    ],
)]
class RoutineReplaceSchema {}
