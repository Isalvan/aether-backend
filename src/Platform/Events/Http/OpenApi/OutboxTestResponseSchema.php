<?php

namespace Platform\Events\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'OutboxTestResponse',
    title: 'Identificador del evento registrado',
    type: 'object',
    required: ['data'],
    properties: [
        new OA\Property(property: 'data', type: 'object', required: ['event_id'], properties: [
            new OA\Property(property: 'event_id', type: 'string', format: 'uuid'),
        ]),
    ]
)]
class OutboxTestResponseSchema {}
