<?php

namespace Zenith\Routines\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithRoutineSlotReplace', type: 'object',
    required: ['options', 'sets'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'notes', type: 'string', nullable: true, maxLength: 1000),
        new OA\Property(property: 'options', type: 'array', minItems: 1, maxItems: 11, uniqueItems: true, items: new OA\Items(type: 'string', format: 'uuid'), description: 'Sistema o propios activos; en PUT se admiten archivados ya presentes en ese mismo hueco. Límite configurable.'),
        new OA\Property(property: 'sets', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithRoutineSetReplace'), maxItems: 30, description: 'Orden determina posición; límite configurable.'),
    ],
)]
class RoutineSlotReplaceSchema {}
