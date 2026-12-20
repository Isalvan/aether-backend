<?php

namespace Flowt\Transactions\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'FlowtTransactionSummaryResponse', type: 'object', required: ['data'], properties: [
    new OA\Property(property: 'data', type: 'object', required: ['from', 'to', 'group_by', 'totals', 'groups'], properties: [
        new OA\Property(property: 'from', type: 'string', format: 'date', nullable: true, description: 'Null en el histórico'),
        new OA\Property(property: 'to', type: 'string', format: 'date', nullable: true),
        new OA\Property(property: 'group_by', type: 'string', nullable: true, enum: ['category', 'month', 'wallet']),
        new OA\Property(property: 'totals', type: 'array', items: new OA\Items(type: 'object', required: ['currency', 'income_minor', 'expense_minor', 'balance_minor', 'income_count', 'expense_count'], properties: [
            new OA\Property(property: 'currency', type: 'string', example: 'EUR'),
            new OA\Property(property: 'income_minor', type: 'integer', format: 'int64'),
            new OA\Property(property: 'expense_minor', type: 'integer', format: 'int64'),
            new OA\Property(property: 'balance_minor', type: 'integer', format: 'int64', description: 'Ingresos menos gastos'),
            new OA\Property(property: 'income_count', type: 'integer'),
            new OA\Property(property: 'expense_count', type: 'integer'),
        ])),
        new OA\Property(property: 'groups', type: 'array', description: 'Vacío sin group_by. Los grupos por mes siguen el orden cronológico. Las demás agrupaciones se ordenan de mayor a menor gasto. Por cartera, los importes conservan el signo relativo al tipo de movimiento. Un abono de un gasto resta gasto en esa cartera.', items: new OA\Items(type: 'object', required: ['key', 'label', 'currency', 'income_minor', 'expense_minor', 'count'], properties: [
            new OA\Property(property: 'key', type: 'string', nullable: true, description: 'Categoría o cartera (UUID) o mes AAAA-MM; null sin categoría'),
            new OA\Property(property: 'label', type: 'string'),
            new OA\Property(property: 'currency', type: 'string'),
            new OA\Property(property: 'income_minor', type: 'integer', format: 'int64'),
            new OA\Property(property: 'expense_minor', type: 'integer', format: 'int64'),
            new OA\Property(property: 'count', type: 'integer'),
        ])),
    ]),
])]
#[OA\Schema(schema: 'FlowtTransactionContextResponse', type: 'object', required: ['data'], properties: [
    new OA\Property(property: 'data', type: 'object', required: ['transaction', 'bank_email', 'has_receipt', 'similar', 'similar_categories'], properties: [
        new OA\Property(property: 'transaction', ref: '#/components/schemas/FlowtTransaction'),
        new OA\Property(property: 'bank_email', type: 'object', nullable: true, properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'), new OA\Property(property: 'sender', type: 'string'),
            new OA\Property(property: 'subject', type: 'string', nullable: true), new OA\Property(property: 'status', type: 'string'),
            new OA\Property(property: 'received_at', type: 'string', format: 'date-time', nullable: true),
        ]),
        new OA\Property(property: 'has_receipt', type: 'boolean'),
        new OA\Property(property: 'similar', type: 'array', items: new OA\Items(type: 'object', properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'), new OA\Property(property: 'concept', type: 'string'),
            new OA\Property(property: 'amount_minor', type: 'integer', format: 'int64'), new OA\Property(property: 'currency', type: 'string'),
            new OA\Property(property: 'occurred_at', type: 'string', format: 'date-time'),
            new OA\Property(property: 'category', type: 'object', nullable: true, properties: [new OA\Property(property: 'id', type: 'string', format: 'uuid'), new OA\Property(property: 'label', type: 'string')]),
        ])),
        new OA\Property(property: 'similar_categories', type: 'array', items: new OA\Items(type: 'object', properties: [
            new OA\Property(property: 'category_id', type: 'string', format: 'uuid', nullable: true), new OA\Property(property: 'label', type: 'string'),
            new OA\Property(property: 'count', type: 'integer'),
        ])),
    ]),
])]
#[OA\Schema(schema: 'FlowtOverviewResponse', type: 'object', required: ['data'], properties: [
    new OA\Property(property: 'data', type: 'object', required: ['today', 'timezone', 'base_currency', 'wallets', 'wallet_totals', 'current_month', 'previous_month', 'subscriptions', 'bank_emails_needing_review'], properties: [
        new OA\Property(property: 'today', type: 'string', format: 'date'),
        new OA\Property(property: 'timezone', type: 'string'),
        new OA\Property(property: 'base_currency', type: 'string'),
        new OA\Property(property: 'wallets', type: 'array', items: new OA\Items(type: 'object')),
        new OA\Property(property: 'wallet_totals', type: 'array', items: new OA\Items(type: 'object')),
        new OA\Property(property: 'current_month', type: 'object'),
        new OA\Property(property: 'previous_month', type: 'object'),
        new OA\Property(property: 'subscriptions', type: 'object'),
        new OA\Property(property: 'bank_emails_needing_review', type: 'integer'),
    ]),
])]
class TransactionInsightSchema {}
