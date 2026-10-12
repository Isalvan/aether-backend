<?php

namespace Platform\Events\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'FailedMessageReprocessResponse',
    title: 'Mensaje devuelto a su consumidor',
    type: 'object',
    required: ['data'],
    properties: [new OA\Property(property: 'data', type: 'object', required: ['message_id', 'consumer'], properties: [
        new OA\Property(property: 'message_id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'consumer', type: 'string'),
    ])]
)]
class FailedMessageReprocessResponseSchema {}
