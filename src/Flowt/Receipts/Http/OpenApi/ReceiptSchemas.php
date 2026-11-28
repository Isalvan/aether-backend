<?php

namespace Flowt\Receipts\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'FlowtReceiptPersonInput', type: 'object', required: ['name'], additionalProperties: false, properties: [
    new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 60, description: 'Único sin distinguir mayúsculas'),
    new OA\Property(property: 'is_me', type: 'boolean', default: false, description: 'Como máximo una persona'),
])]
#[OA\Schema(schema: 'FlowtReceiptPerson', type: 'object', required: ['name', 'is_me', 'amount_minor'], properties: [
    new OA\Property(property: 'name', type: 'string'),
    new OA\Property(property: 'is_me', type: 'boolean'),
    new OA\Property(property: 'amount_minor', type: 'integer', format: 'int64', description: 'Parte exacta; puede ser negativa si solo le tocan descuentos'),
])]
#[OA\Schema(schema: 'FlowtReceiptLineInput', type: 'object', required: ['description', 'amount_minor'], additionalProperties: false, properties: [
    new OA\Property(property: 'description', type: 'string', minLength: 1, maxLength: 120),
    new OA\Property(property: 'quantity', type: 'number', exclusiveMinimum: 0, maximum: 100000, default: 1),
    new OA\Property(property: 'amount_minor', type: 'integer', minimum: -1000000, maximum: 1000000, description: 'Importe de la línea ya multiplicado; negativo en descuentos'),
    new OA\Property(property: 'people', type: 'array', maxItems: 12, description: 'Índices de people; vacío o ausente reparte entre todas', items: new OA\Items(type: 'integer', minimum: 0, maximum: 11)),
])]
#[OA\Schema(schema: 'FlowtReceiptRequest', type: 'object', required: ['merchant', 'lines'], additionalProperties: false, properties: [
    new OA\Property(property: 'merchant', type: 'string', minLength: 1, maxLength: 120),
    new OA\Property(property: 'scanned', type: 'boolean', default: false, description: 'Marca scanned_at la primera vez'),
    new OA\Property(property: 'lines', type: 'array', minItems: 1, maxItems: 150, items: new OA\Items(ref: '#/components/schemas/FlowtReceiptLineInput')),
    new OA\Property(property: 'people', type: 'array', nullable: true, minItems: 1, maxItems: 12, description: 'Ausente o null: sin reparto', items: new OA\Items(ref: '#/components/schemas/FlowtReceiptPersonInput')),
])]
#[OA\Schema(schema: 'FlowtReceipt', type: 'object',
    required: ['transaction_id', 'merchant', 'total_minor', 'lines_total_minor', 'difference_minor', 'lines', 'people', 'scanned_at', 'created_at', 'updated_at'],
    properties: [
        new OA\Property(property: 'transaction_id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'merchant', type: 'string'),
        new OA\Property(property: 'total_minor', type: 'integer', format: 'int64', description: 'Importe del gasto'),
        new OA\Property(property: 'lines_total_minor', type: 'integer', format: 'int64'),
        new OA\Property(property: 'difference_minor', type: 'integer', format: 'int64', description: 'total_minor menos la suma de las líneas'),
        new OA\Property(property: 'lines', type: 'array', items: new OA\Items(type: 'object', required: ['description', 'quantity', 'amount_minor', 'people'], properties: [
            new OA\Property(property: 'description', type: 'string'), new OA\Property(property: 'quantity', type: 'number'),
            new OA\Property(property: 'amount_minor', type: 'integer'), new OA\Property(property: 'people', type: 'array', items: new OA\Items(type: 'integer')),
        ])),
        new OA\Property(property: 'people', type: 'array', nullable: true, items: new OA\Items(ref: '#/components/schemas/FlowtReceiptPerson')),
        new OA\Property(property: 'scanned_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time'),
    ]
)]
#[OA\Schema(schema: 'FlowtReceiptResponse', type: 'object', required: ['data'], properties: [
    new OA\Property(property: 'data', ref: '#/components/schemas/FlowtReceipt'),
])]
#[OA\Schema(schema: 'FlowtReceiptSplitRequest', type: 'object', required: ['total_minor', 'lines', 'people'], additionalProperties: false, properties: [
    new OA\Property(property: 'total_minor', type: 'integer', format: 'int64', minimum: 1),
    new OA\Property(property: 'lines', type: 'array', minItems: 1, maxItems: 150, items: new OA\Items(type: 'object', required: ['amount_minor'], properties: [
        new OA\Property(property: 'amount_minor', type: 'integer', minimum: -1000000, maximum: 1000000),
        new OA\Property(property: 'people', type: 'array', maxItems: 12, items: new OA\Items(type: 'integer', minimum: 0, maximum: 11)),
    ])),
    new OA\Property(property: 'people', type: 'array', minItems: 1, maxItems: 12, items: new OA\Items(ref: '#/components/schemas/FlowtReceiptPersonInput')),
])]
#[OA\Schema(schema: 'FlowtReceiptSplitResponse', type: 'object', required: ['data'], properties: [
    new OA\Property(property: 'data', type: 'object', required: ['total_minor', 'lines_total_minor', 'difference_minor', 'people'], properties: [
        new OA\Property(property: 'total_minor', type: 'integer', format: 'int64'),
        new OA\Property(property: 'lines_total_minor', type: 'integer', format: 'int64'),
        new OA\Property(property: 'difference_minor', type: 'integer', format: 'int64'),
        new OA\Property(property: 'people', type: 'array', items: new OA\Items(ref: '#/components/schemas/FlowtReceiptPerson')),
    ]),
])]
class ReceiptSchemas {}
