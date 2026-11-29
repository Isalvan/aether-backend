<?php

namespace Flowt\Receipts\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'FlowtReceiptScanResponse', type: 'object', required: ['data'], properties: [
    new OA\Property(property: 'data', type: 'object',
        required: ['merchant', 'date', 'total_minor', 'currency', 'category', 'lines', 'lines_total_minor', 'difference_minor', 'balanced', 'match'],
        properties: [
            new OA\Property(property: 'merchant', type: 'string', maxLength: 120),
            new OA\Property(property: 'date', type: 'string', format: 'date', nullable: true, description: 'Null si falta, es ilegible o es futura'),
            new OA\Property(property: 'total_minor', type: 'integer', minimum: 1, maximum: 1000000),
            new OA\Property(property: 'currency', type: 'string', example: 'EUR'),
            new OA\Property(property: 'category', type: 'object', nullable: true, description: 'Sugerencia dentro de las categorías de gasto de la cuenta', required: ['id', 'code', 'label'], properties: [
                new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'code', type: 'string', nullable: true, description: 'Código del catálogo de Flowt; null en categorías propias'),
                new OA\Property(property: 'label', type: 'string'),
            ]),
            new OA\Property(property: 'lines', type: 'array', items: new OA\Items(type: 'object', required: ['description', 'quantity', 'amount_minor'], properties: [
                new OA\Property(property: 'description', type: 'string'), new OA\Property(property: 'quantity', type: 'number'),
                new OA\Property(property: 'amount_minor', type: 'integer'),
            ])),
            new OA\Property(property: 'lines_total_minor', type: 'integer'),
            new OA\Property(property: 'difference_minor', type: 'integer'),
            new OA\Property(property: 'balanced', type: 'boolean', description: 'Diferencia de 5 céntimos o menos'),
            new OA\Property(property: 'match', type: 'object', nullable: true, description: 'Gasto ya registrado con el mismo importe (±1 céntimo) a tres días o menos, sin ticket; gana el que nombra al comercio', required: ['id', 'concept', 'amount_minor', 'currency', 'occurred_at'], properties: [
                new OA\Property(property: 'id', type: 'string', format: 'uuid'), new OA\Property(property: 'concept', type: 'string'),
                new OA\Property(property: 'amount_minor', type: 'integer'), new OA\Property(property: 'currency', type: 'string'),
                new OA\Property(property: 'occurred_at', type: 'string', format: 'date-time'),
            ]),
        ]),
])]
class ReceiptScanSchemas {}
