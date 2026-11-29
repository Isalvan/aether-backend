<?php

namespace Flowt\Transactions\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'FlowtPostTransactionRequest', type: 'object', required: ['kind', 'concept', 'amount_minor'],
    description: 'Ingreso/gasto: wallet_id o entries, nunca ambos. Transferencia: from_wallet_id y to_wallet_id distintos; no admite category_id (ni null), wallet_id ni entries. Todas las carteras deben ser propias, activas y de la misma divisa. La categoría debe ser visible, no eliminada y aplicable. Se permite saldo negativo. source es manual y currency se deriva de las carteras; no se envían.',
    properties: [
        new OA\Property(property: 'kind', type: 'string', enum: ['income', 'expense', 'transfer'], description: 'adjustment se rechaza con 422'),
        new OA\Property(property: 'concept', type: 'string', minLength: 1, maxLength: 500, description: 'Recortado; sin caracteres de control ni saltos de línea'),
        new OA\Property(property: 'amount_minor', type: 'integer', format: 'int64', minimum: 1, maximum: 1000000000000,
            description: 'Número JSON entero estricto, sujeto a flowt.max_amount_minor. Rechaza floats, notación exponencial, cadenas (también "1250"), booleanos, cero y valores fuera de rango.', example: 1250),
        new OA\Property(property: 'occurred_at', type: 'string', format: 'date-time', description: 'ISO 8601 con zona horaria explícita; por defecto ahora. Como máximo un día futuro; se guarda en UTC.'),
        new OA\Property(property: 'category_id', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'is_internal', type: 'boolean', default: false, description: 'Solo ingresos y gastos: movimiento entre cuentas propias que no cuenta en los totales'),
        new OA\Property(property: 'subscription_id', type: 'string', format: 'uuid', nullable: true, description: 'Solo gastos: suscripción propia y no eliminada. null elimina el enlace.'),
        new OA\Property(property: 'notes', type: 'string', nullable: true, maxLength: 2000),
        new OA\Property(property: 'financial_account_id', type: 'string', format: 'uuid', nullable: true, description: 'Banco propio y activo; null retira el enlace descriptivo sin cambiar los asientos'),
        new OA\Property(property: 'wallet_id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'entries', type: 'array', minItems: 1, maxItems: 20,
            description: 'Carteras sin repetir, importes positivos cuya suma exacta coincide con amount_minor. El gasto se guarda con signo negativo.',
            items: new OA\Items(type: 'object', required: ['wallet_id', 'amount_minor'], additionalProperties: false, properties: [
                new OA\Property(property: 'wallet_id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'amount_minor', type: 'integer', format: 'int64', minimum: 1, maximum: 1000000000000, description: 'Número JSON entero estricto positivo'),
            ])),
        new OA\Property(property: 'from_wallet_id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'to_wallet_id', type: 'string', format: 'uuid'),
    ],
    oneOf: [
        new OA\Schema(properties: [new OA\Property(property: 'kind', enum: ['income', 'expense'])],
            not: new OA\Schema(anyOf: [new OA\Schema(required: ['wallet_id']), new OA\Schema(required: ['entries']), new OA\Schema(required: ['from_wallet_id']), new OA\Schema(required: ['to_wallet_id'])])),
        new OA\Schema(required: ['wallet_id'], properties: [new OA\Property(property: 'kind', enum: ['income', 'expense'])],
            not: new OA\Schema(anyOf: [new OA\Schema(required: ['entries']), new OA\Schema(required: ['from_wallet_id']), new OA\Schema(required: ['to_wallet_id'])])),
        new OA\Schema(required: ['entries'], properties: [new OA\Property(property: 'kind', enum: ['income', 'expense'])],
            not: new OA\Schema(anyOf: [new OA\Schema(required: ['wallet_id']), new OA\Schema(required: ['from_wallet_id']), new OA\Schema(required: ['to_wallet_id'])])),
        new OA\Schema(required: ['from_wallet_id', 'to_wallet_id'], properties: [new OA\Property(property: 'kind', enum: ['transfer'])],
            not: new OA\Schema(anyOf: [new OA\Schema(required: ['category_id']), new OA\Schema(required: ['wallet_id']), new OA\Schema(required: ['entries'])])),
    ]
)]
#[OA\Schema(
    schema: 'FlowtUpdateTransactionRequest', type: 'object',
    description: 'Solo campos no financieros. Enviar amount_minor, kind, entries o cualquier identificador de cartera produce 422, también con null o el mismo valor. Un movimiento anulado produce 409. No cambia el saldo ni audita.',
    additionalProperties: false,
    properties: [
        new OA\Property(property: 'concept', type: 'string', minLength: 1, maxLength: 500, description: 'Recortado; sin controles ni saltos de línea'),
        new OA\Property(property: 'category_id', type: 'string', format: 'uuid', nullable: true, description: 'null elimina la categoría; una transferencia solo permite null'),
        new OA\Property(property: 'notes', type: 'string', nullable: true, maxLength: 2000),
        new OA\Property(property: 'occurred_at', type: 'string', format: 'date-time', description: 'ISO 8601 con zona; máximo un día futuro; se guarda en UTC'),
        new OA\Property(property: 'subscription_id', type: 'string', format: 'uuid', nullable: true, description: 'Solo gastos: suscripción propia y no eliminada; null retira el enlace. Los enlaces históricos se conservan al borrar la suscripción.'),
        new OA\Property(property: 'financial_account_id', type: 'string', format: 'uuid', nullable: true, description: 'Banco propio y activo; null retira el enlace descriptivo sin cambiar los asientos'),
        new OA\Property(property: 'tax_kind', type: 'string', nullable: true, enum: ['interest', 'dividends', 'investment_sale', 'investment_purchase', 'pension', 'donation', 'union_fee', 'professional_fee', 'rent', 'other', 'none'], description: 'Marca «Renta» del usuario; manda sobre la propuesta de la IA. none la descarta y null devuelve la decisión a la propuesta. Solo ingresos y gastos.'),
        new OA\Property(property: 'is_internal', type: 'boolean', description: 'Solo ingresos y gastos'),
    ]
)]
class TransactionRequestSchema {}
