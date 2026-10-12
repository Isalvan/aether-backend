<?php

namespace Platform\Events\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'FailedMessage',
    title: 'Mensaje de integración fallido, sin payload',
    type: 'object',
    required: ['message_id', 'consumer', 'event_name', 'event_version', 'producer', 'user_id', 'correlation_id', 'occurred_at', 'failed_at', 'attempts', 'error', 'reprocessed'],
    properties: [
        new OA\Property(property: 'message_id', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'consumer', type: 'string'),
        new OA\Property(property: 'event_name', type: 'string', nullable: true),
        new OA\Property(property: 'event_version', type: 'integer', nullable: true),
        new OA\Property(property: 'producer', type: 'string', nullable: true),
        new OA\Property(property: 'user_id', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'correlation_id', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'occurred_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'failed_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'attempts', type: 'integer', minimum: 1),
        new OA\Property(property: 'error', type: 'string', maxLength: 500, nullable: true),
        new OA\Property(property: 'reprocessed', type: 'integer', minimum: 0),
    ]
)]
class FailedMessageSchema {}
