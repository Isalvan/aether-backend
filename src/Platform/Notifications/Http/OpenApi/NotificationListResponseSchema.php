<?php

namespace Platform\Notifications\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'NotificationListResponse', title: 'Bandeja paginada', type: 'object', required: ['data', 'meta'], properties: [
    new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/InternalNotification')),
    new OA\Property(property: 'meta', type: 'object', required: ['current_page', 'per_page', 'total', 'last_page', 'unread_count'], properties: [
        new OA\Property(property: 'current_page', type: 'integer'),
        new OA\Property(property: 'per_page', type: 'integer'),
        new OA\Property(property: 'total', type: 'integer'),
        new OA\Property(property: 'last_page', type: 'integer'),
        new OA\Property(property: 'unread_count', type: 'integer'),
    ]),
])]
class NotificationListResponseSchema {}
