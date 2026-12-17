<?php

namespace Zenith\Routines\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithRoutineCreate', type: 'object',
    required: ['name', 'slots'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid', description: 'Opcional: id generado en la app. Reintentar con el mismo id devuelve lo ya creado; un id de otra cuenta o borrado responde 409.'),
        new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 160),
        new OA\Property(property: 'rest', ref: '#/components/schemas/ZenithRest', nullable: true),
        new OA\Property(property: 'notes', type: 'string', nullable: true, maxLength: 2000),
        new OA\Property(property: 'slots', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithRoutineSlotCreate'), maxItems: 50, description: 'Orden determina posición; límite configurable.'),
    ],
)]
class RoutineCreateSchema {}
