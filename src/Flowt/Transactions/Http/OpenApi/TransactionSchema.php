<?php

namespace Flowt\Transactions\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'FlowtTransaction', type: 'object',
    required: ['id', 'kind', 'status', 'concept', 'amount_minor', 'currency', 'occurred_at', 'category', 'notes', 'source', 'entries', 'created_at', 'updated_at', 'voided_at'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'kind', type: 'string', enum: ['income', 'expense', 'transfer', 'adjustment']),
        new OA\Property(property: 'status', type: 'string', enum: ['posted', 'voided']),
        new OA\Property(property: 'concept', type: 'string', maxLength: 500),
        new OA\Property(property: 'amount_minor', type: 'integer', format: 'int64', description: 'Importe exacto en unidades mínimas de currency', example: 1250),
        new OA\Property(property: 'currency', type: 'string', example: 'EUR'),
        new OA\Property(property: 'occurred_at', type: 'string', format: 'date-time', description: 'Instante UTC'),
        new OA\Property(property: 'category', type: 'object', nullable: true, required: ['id', 'label'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'), new OA\Property(property: 'label', type: 'string'),
        ]),
        new OA\Property(property: 'notes', type: 'string', nullable: true),
        new OA\Property(property: 'source', type: 'string', enum: ['manual', 'email', 'import', 'automation', 'migration']),
        new OA\Property(property: 'entries', type: 'array', items: new OA\Items(type: 'object', required: ['wallet_id', 'wallet_name', 'amount_minor'], properties: [
            new OA\Property(property: 'wallet_id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'wallet_name', type: 'string'),
            new OA\Property(property: 'amount_minor', type: 'integer', format: 'int64', description: 'Con signo: positivo entra, negativo sale'),
        ])),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', description: 'Instante UTC'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time', description: 'Instante UTC'),
        new OA\Property(property: 'voided_at', type: 'string', format: 'date-time', nullable: true, description: 'Instante UTC'),
    ]
)]
#[OA\Schema(schema: 'FlowtTransactionResponse', type: 'object', required: ['data'], properties: [
    new OA\Property(property: 'data', ref: '#/components/schemas/FlowtTransaction'),
])]
#[OA\Schema(schema: 'FlowtTransactionListResponse', type: 'object', required: ['data', 'meta'], properties: [
    new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/FlowtTransaction')),
    new OA\Property(property: 'meta', ref: '#/components/schemas/PaginationMeta'),
])]
class TransactionSchema {}
