<?php

namespace Flowt\Transactions\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'FlowtTransaction', type: 'object',
    required: ['id', 'kind', 'status', 'concept', 'amount_minor', 'compensated_minor', 'net_amount_minor', 'compensations', 'currency', 'occurred_at', 'category', 'subscription', 'financial_account', 'original_concept', 'notes', 'source', 'tax', 'entries', 'created_at', 'updated_at', 'voided_at', 'suggested_category', 'is_internal', 'receipt', 'dismissed_duplicate_ids', 'dismissed_compensation_ids'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'kind', type: 'string', enum: ['income', 'expense', 'transfer', 'adjustment']),
        new OA\Property(property: 'status', type: 'string', enum: ['posted', 'voided']),
        new OA\Property(property: 'concept', type: 'string', maxLength: 500),
        new OA\Property(property: 'amount_minor', type: 'integer', format: 'int64', description: 'Importe exacto en unidades mínimas de currency', example: 1250),
        new OA\Property(property: 'compensated_minor', type: 'integer', format: 'int64', description: 'Suma exacta de enlaces cuyos dos movimientos siguen contabilizados; cero si no hay'),
        new OA\Property(property: 'net_amount_minor', type: 'integer', format: 'int64', description: 'Importe menos lo compensado; en transferencias igual al importe'),
        new OA\Property(property: 'compensations', type: 'array', description: 'Enlaces activos con el movimiento del otro lado; vacía si el movimiento está anulado', items: new OA\Items(type: 'object', required: ['transaction_id', 'concept', 'kind', 'amount_minor'], properties: [
            new OA\Property(property: 'transaction_id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'concept', type: 'string'),
            new OA\Property(property: 'kind', type: 'string', enum: ['income', 'expense']),
            new OA\Property(property: 'amount_minor', type: 'integer', format: 'int64', minimum: 1),
        ])),
        new OA\Property(property: 'currency', type: 'string', example: 'EUR'),
        new OA\Property(property: 'occurred_at', type: 'string', format: 'date-time', description: 'Instante UTC'),
        new OA\Property(property: 'category', type: 'object', nullable: true, required: ['id', 'code', 'label'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'code', type: 'string', nullable: true, description: 'Código del catálogo de Flowt; null en categorías propias'),
            new OA\Property(property: 'label', type: 'string'),
        ]),
        new OA\Property(property: 'suggested_category', type: 'object', nullable: true, description: 'Propuesta del lector de correos para confirmar; nunca sustituye a category', required: ['id', 'code', 'label', 'confidence'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'code', type: 'string', nullable: true),
            new OA\Property(property: 'label', type: 'string'),
            new OA\Property(property: 'confidence', type: 'string', enum: ['alta', 'media', 'baja']),
        ]),
        new OA\Property(property: 'is_internal', type: 'boolean', description: 'Ingreso o gasto entre cuentas propias que no cuenta en los totales'),
        new OA\Property(property: 'receipt', nullable: true, description: 'Ticket guardado del gasto, con people[].paid', allOf: [new OA\Schema(ref: '#/components/schemas/FlowtReceipt')]),
        new OA\Property(property: 'dismissed_duplicate_ids', type: 'array', description: 'Movimientos marcados como «no es duplicado» de este', items: new OA\Items(type: 'string', format: 'uuid')),
        new OA\Property(property: 'dismissed_compensation_ids', type: 'array', description: 'En ingresos: gastos cuya propuesta de compensación se descartó, de la más antigua a la más reciente (máx. 200)', items: new OA\Items(type: 'string', format: 'uuid')),
        new OA\Property(property: 'notes', type: 'string', nullable: true),
        new OA\Property(property: 'original_concept', type: 'string', nullable: true),
        new OA\Property(property: 'financial_account', type: 'object', nullable: true, required: ['id', 'name'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'), new OA\Property(property: 'name', type: 'string'),
        ]),
        new OA\Property(property: 'subscription', type: 'object', nullable: true, required: ['id', 'name'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'), new OA\Property(property: 'name', type: 'string'),
        ]),
        new OA\Property(property: 'source', type: 'string', enum: ['manual', 'email', 'import', 'automation', 'migration']),
        new OA\Property(property: 'tax', type: 'object', description: 'Marca «Renta». kind es lo que cuenta: la marca del usuario o, sin ella, la propuesta de la IA', required: ['kind', 'label', 'source', 'user_mark', 'suggested'], properties: [
            new OA\Property(property: 'kind', type: 'string', nullable: true, enum: ['interest', 'dividends', 'investment_sale', 'investment_purchase', 'pension', 'donation', 'union_fee', 'professional_fee', 'rent', 'other']),
            new OA\Property(property: 'label', type: 'string', nullable: true),
            new OA\Property(property: 'source', type: 'string', nullable: true, enum: ['user', 'ai']),
            new OA\Property(property: 'user_mark', type: 'string', nullable: true, enum: ['interest', 'dividends', 'investment_sale', 'investment_purchase', 'pension', 'donation', 'union_fee', 'professional_fee', 'rent', 'other', 'none'], description: 'none: el usuario descartó la propuesta'),
            new OA\Property(property: 'suggested', type: 'string', nullable: true, enum: ['interest', 'dividends', 'investment_sale', 'investment_purchase', 'pension', 'donation', 'union_fee', 'professional_fee', 'rent', 'other']),
        ]),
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
#[OA\Schema(schema: 'FlowtCorrectTransactionResponse', type: 'object', required: ['data', 'meta'], properties: [
    new OA\Property(property: 'data', ref: '#/components/schemas/FlowtTransaction'),
    new OA\Property(property: 'meta', type: 'object', required: ['voided_transaction_id'], properties: [
        new OA\Property(property: 'voided_transaction_id', type: 'string', format: 'uuid'),
    ]),
])]
class TransactionSchema {}
