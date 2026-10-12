<?php

namespace Platform\Notifications\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'InternalNotification', title: 'Notificación interna', type: 'object',
    required: ['id', 'type', 'title', 'body', 'action_url', 'application', 'context', 'read_at', 'created_at', 'expires_at'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'type', type: 'string', maxLength: 100),
        new OA\Property(property: 'title', type: 'string', maxLength: 200),
        new OA\Property(property: 'body', type: 'string', maxLength: 2000),
        new OA\Property(property: 'action_url', description: 'Ruta interna', type: 'string', maxLength: 2000, nullable: true),
        new OA\Property(property: 'application', type: 'object', nullable: true, required: ['key', 'name'], properties: [
            new OA\Property(property: 'key', type: 'string'),
            new OA\Property(property: 'name', type: 'string'),
        ]),
        new OA\Property(property: 'context', description: 'Hasta 20 claves con valores escalares o nulos, sin secretos; máximo 4 KB', type: 'object', additionalProperties: new OA\AdditionalProperties),
        new OA\Property(property: 'read_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'expires_at', type: 'string', format: 'date-time', nullable: true),
    ]
)]
class NotificationSchema {}
