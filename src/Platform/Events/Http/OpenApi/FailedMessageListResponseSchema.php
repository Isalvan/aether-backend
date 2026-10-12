<?php

namespace Platform\Events\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'FailedMessageListResponse',
    title: 'Mensajes fallidos y límite de lectura por consumidor',
    type: 'object',
    required: ['data', 'meta'],
    properties: [
        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/FailedMessage')),
        new OA\Property(property: 'meta', type: 'object', required: ['total', 'truncated'], properties: [
            new OA\Property(property: 'total', type: 'integer', minimum: 0),
            new OA\Property(property: 'truncated', type: 'boolean'),
        ]),
    ]
)]
class FailedMessageListResponseSchema {}
