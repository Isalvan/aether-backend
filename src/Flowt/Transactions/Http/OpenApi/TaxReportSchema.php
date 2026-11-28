<?php

namespace Flowt\Transactions\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'FlowtTaxReportResponse', type: 'object', required: ['data'], properties: [
    new OA\Property(property: 'data', type: 'object', required: ['year', 'pending_confirmation', 'groups'], properties: [
        new OA\Property(property: 'year', type: 'integer'),
        new OA\Property(property: 'pending_confirmation', type: 'integer', description: 'Movimientos que cuentan por propuesta de la IA y el usuario aún no ha confirmado'),
        new OA\Property(property: 'groups', type: 'array', items: new OA\Items(type: 'object', required: ['kind', 'label', 'section', 'currency', 'income_minor', 'expense_minor', 'transactions'], properties: [
            new OA\Property(property: 'kind', type: 'string', enum: ['interest', 'dividends', 'investment_sale', 'investment_purchase', 'pension', 'donation', 'union_fee', 'professional_fee', 'rent', 'other']),
            new OA\Property(property: 'label', type: 'string'),
            new OA\Property(property: 'section', type: 'string', description: 'Apartado de la declaración'),
            new OA\Property(property: 'currency', type: 'string', example: 'EUR'),
            new OA\Property(property: 'income_minor', type: 'integer', format: 'int64'),
            new OA\Property(property: 'expense_minor', type: 'integer', format: 'int64'),
            new OA\Property(property: 'transactions', type: 'array', items: new OA\Items(type: 'object', required: ['id', 'kind', 'concept', 'amount_minor', 'occurred_at', 'source'], properties: [
                new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'kind', type: 'string', enum: ['income', 'expense']),
                new OA\Property(property: 'concept', type: 'string'),
                new OA\Property(property: 'amount_minor', type: 'integer', format: 'int64'),
                new OA\Property(property: 'occurred_at', type: 'string', format: 'date-time', description: 'Instante UTC'),
                new OA\Property(property: 'source', type: 'string', enum: ['user', 'ai']),
            ])),
        ])),
    ]),
])]
class TaxReportSchema {}
