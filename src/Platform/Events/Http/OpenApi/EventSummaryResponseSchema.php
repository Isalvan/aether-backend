<?php

namespace Platform\Events\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'EventSummaryResponse',
    title: 'Estado de la bandeja de salida y los consumidores',
    type: 'object',
    required: ['data'],
    properties: [new OA\Property(property: 'data', type: 'object', required: ['broker', 'outbox', 'consumers'], properties: [
        new OA\Property(property: 'broker', type: 'object', required: ['reachable'], properties: [
            new OA\Property(property: 'reachable', type: 'boolean'),
        ]),
        new OA\Property(property: 'outbox', type: 'object', required: ['pending', 'retrying', 'published'], properties: [
            new OA\Property(property: 'pending', type: 'integer', minimum: 0),
            new OA\Property(property: 'retrying', type: 'integer', minimum: 0),
            new OA\Property(property: 'published', type: 'integer', minimum: 0),
        ]),
        new OA\Property(property: 'consumers', type: 'array', items: new OA\Items(type: 'object', required: ['name', 'events', 'queued', 'failed'], properties: [
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'events', type: 'array', items: new OA\Items(type: 'string')),
            new OA\Property(property: 'queued', type: 'integer', minimum: 0, nullable: true),
            new OA\Property(property: 'failed', type: 'integer', minimum: 0, nullable: true),
        ])),
    ])]
)]
class EventSummaryResponseSchema {}
