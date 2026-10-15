<?php

namespace Zenith\BodyWeight\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithBodyWeightSummary', type: 'object',
    required: ['count', 'latest', 'previous', 'delta_kg', 'days_since_latest', 'average_7d_kg', 'month_first', 'month_delta_kg', 'min_kg', 'max_kg', 'target_weight_kg'],
    properties: [
        new OA\Property(property: 'count', type: 'integer'),
        new OA\Property(property: 'latest', ref: '#/components/schemas/ZenithBodyWeight', nullable: true),
        new OA\Property(property: 'previous', ref: '#/components/schemas/ZenithBodyWeight', nullable: true),
        new OA\Property(property: 'delta_kg', type: 'number', nullable: true),
        new OA\Property(property: 'days_since_latest', type: 'integer', nullable: true),
        new OA\Property(property: 'average_7d_kg', type: 'number', nullable: true, description: 'Ventana de siete días naturales terminada en la última fecha; media disponible con una entrada.'),
        new OA\Property(property: 'month_first', ref: '#/components/schemas/ZenithBodyWeight', nullable: true),
        new OA\Property(property: 'month_delta_kg', type: 'number', nullable: true, description: 'null con una única entrada en el mes de la última'),
        new OA\Property(property: 'min_kg', type: 'number', nullable: true),
        new OA\Property(property: 'max_kg', type: 'number', nullable: true),
        new OA\Property(property: 'target_weight_kg', type: 'number', nullable: true),
    ],
)]
class BodyWeightSummarySchema {}
