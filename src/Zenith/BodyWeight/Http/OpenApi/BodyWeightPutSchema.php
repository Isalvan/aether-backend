<?php

namespace Zenith\BodyWeight\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithBodyWeightPut', type: 'object',
    description: 'Campos opcionales omitidos conservan el valor existente.',
    required: ['weight_kg'],
    properties: [
        new OA\Property(property: 'weight_kg', type: 'number', minimum: 0, exclusiveMinimum: true, maximum: 1000),
        new OA\Property(property: 'note', type: 'string', nullable: true, maxLength: 1000),
        new OA\Property(property: 'measured_at', type: 'string', format: 'date-time', nullable: true, description: 'ISO 8601 con segundos y zona explícita. Se devuelve en UTC. null borra la hora.'),
    ],
)]
class BodyWeightPutSchema {}
