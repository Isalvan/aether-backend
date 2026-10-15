<?php

namespace Zenith\BodyWeight\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithBodyWeight', type: 'object',
    required: ['id', 'log_date', 'weight_kg', 'note', 'measured_at', 'created_at', 'updated_at'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'log_date', type: 'string', format: 'date'),
        new OA\Property(property: 'weight_kg', type: 'number', minimum: 0, exclusiveMinimum: true, maximum: 1000),
        new OA\Property(property: 'note', type: 'string', nullable: true, maxLength: 1000),
        new OA\Property(property: 'measured_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', readOnly: true),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time', readOnly: true),
    ],
)]
class BodyWeightSchema {}
