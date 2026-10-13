<?php

namespace Zenith\Routines\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithRoutineSlot', type: 'object',
    required: ['id', 'position', 'notes', 'options', 'sets'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'position', type: 'integer', minimum: 0, readOnly: true),
        new OA\Property(property: 'notes', type: 'string', nullable: true, maxLength: 1000),
        new OA\Property(property: 'options', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithRoutineOption')),
        new OA\Property(property: 'sets', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithRoutineSet')),
    ],
)]
class RoutineSlotSchema {}
