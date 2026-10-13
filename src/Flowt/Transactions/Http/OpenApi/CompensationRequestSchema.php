<?php

namespace Flowt\Transactions\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'FlowtCompensationRequest', type: 'object', required: ['allocations'],
    properties: [
        new OA\Property(property: 'allocations', type: 'array', minItems: 1, maxItems: 20,
            description: 'Movimientos propios, contabilizados, del tipo contrario y de la misma divisa. Sin repetir ni apuntar al movimiento base. Cada importe respeta ambos disponibles y la suma respeta el del base. Otra petición sobre la misma pareja incrementa su importe.',
            items: new OA\Items(type: 'object', required: ['transaction_id', 'amount_minor'], additionalProperties: false, properties: [
                new OA\Property(property: 'transaction_id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'amount_minor', type: 'integer', format: 'int64', minimum: 1, description: 'Número JSON entero estricto mayor que cero; rechaza decimales, cadenas y booleanos'),
            ])),
    ]
)]
class CompensationRequestSchema {}
