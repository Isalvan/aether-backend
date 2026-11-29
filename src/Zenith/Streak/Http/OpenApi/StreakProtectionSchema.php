<?php

namespace Zenith\Streak\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'ZenithStreakProtection', type: 'object', required: ['id', 'date', 'reason', 'zone', 'notes', 'created_at', 'updated_at'], properties: [
    new OA\Property(property: 'id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'date', type: 'string', format: 'date'),
    new OA\Property(property: 'reason', type: 'string', enum: ['sick', 'injury', 'vacation', 'personal', 'other']),
    new OA\Property(property: 'zone', type: 'string', nullable: true, maxLength: 100, description: 'Zona de la lesión; solo con reason injury.'),
    new OA\Property(property: 'notes', type: 'string', nullable: true, maxLength: 500),
    new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
    new OA\Property(property: 'updated_at', type: 'string', format: 'date-time'),
])]
class StreakProtectionSchema {}
