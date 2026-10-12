<?php

namespace Platform\Notifications\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'NotificationUnreadCountResponse', title: 'Contador de no leídas', type: 'object', required: ['data'], properties: [
    new OA\Property(property: 'data', type: 'object', required: ['unread_count'], properties: [
        new OA\Property(property: 'unread_count', type: 'integer', minimum: 0),
    ]),
])]
class NotificationUnreadCountResponseSchema {}
