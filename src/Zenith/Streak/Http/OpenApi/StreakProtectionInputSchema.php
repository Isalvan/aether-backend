<?php

namespace Zenith\Streak\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'ZenithStreakProtectionInput', type: 'object', required: ['reason'], properties: [
    new OA\Property(property: 'reason', type: 'string', enum: ['sick', 'injury', 'vacation', 'personal', 'other']),
    new OA\Property(property: 'zone', type: 'string', nullable: true, minLength: 1, maxLength: 100, description: 'Solo con reason injury (si no, HTTP 422). Omitir conserva la zona al actualizar; null la borra; cambiar a otro motivo la borra.'),
    new OA\Property(property: 'notes', type: 'string', nullable: true, maxLength: 500, description: 'Omitir conserva la nota al actualizar; null la borra.'),
])]
class StreakProtectionInputSchema {}
