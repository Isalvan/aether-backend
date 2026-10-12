<?php

namespace Platform\Events\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'OutboxMessage',
    title: 'Evento en la bandeja de salida, sin payload',
    type: 'object',
    required: ['id', 'event_name', 'event_version', 'producer', 'aggregate_type', 'aggregate_id', 'user_id', 'correlation_id', 'status', 'attempts', 'last_error', 'occurred_at', 'available_at', 'published_at'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'event_name', type: 'string', maxLength: 160),
        new OA\Property(property: 'event_version', type: 'integer', minimum: 1),
        new OA\Property(property: 'producer', type: 'string', maxLength: 60),
        new OA\Property(property: 'aggregate_type', type: 'string', maxLength: 120),
        new OA\Property(property: 'aggregate_id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'user_id', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'correlation_id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'status', type: 'string', enum: ['pending', 'retrying', 'published']),
        new OA\Property(property: 'attempts', type: 'integer', minimum: 0),
        new OA\Property(property: 'last_error', type: 'string', maxLength: 500, nullable: true),
        new OA\Property(property: 'occurred_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'available_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'published_at', type: 'string', format: 'date-time', nullable: true),
    ]
)]
class OutboxMessageSchema {}
