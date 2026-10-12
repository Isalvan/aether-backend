<?php

namespace Platform\Notifications\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'NotificationResponse', title: 'Notificación propia', type: 'object', required: ['data'], properties: [
    new OA\Property(property: 'data', ref: '#/components/schemas/InternalNotification'),
])]
class NotificationResponseSchema {}
