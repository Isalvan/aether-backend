<?php

namespace Zenith\Streak\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'ZenithStreakProtectionInput', type: 'object', required: ['reason'], properties: [
    new OA\Property(property: 'reason', type: 'string', enum: ['sick', 'vacation', 'personal', 'other']),
    new OA\Property(property: 'notes', type: 'string', nullable: true, maxLength: 500, description: 'Omitir conserva la nota al actualizar; null la borra.'),
])]
class StreakProtectionInputSchema {}
