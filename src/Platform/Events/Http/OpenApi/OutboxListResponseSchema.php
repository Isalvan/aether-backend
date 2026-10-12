<?php

namespace Platform\Events\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'OutboxListResponse',
    title: 'Bandeja de salida paginada',
    type: 'object',
    required: ['data', 'meta'],
    properties: [
        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/OutboxMessage')),
        new OA\Property(property: 'meta', ref: '#/components/schemas/PaginationMeta'),
    ]
)]
class OutboxListResponseSchema {}
