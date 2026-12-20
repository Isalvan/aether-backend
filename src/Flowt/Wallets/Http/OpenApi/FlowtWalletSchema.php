<?php

namespace Flowt\Wallets\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'FlowtWallet', type: 'object', required: ['id', 'name', 'currency', 'wallet_type', 'allocation_type', 'fixed_allocation_minor', 'allocation_basis_points', 'goal_amount_minor', 'cap_at_goal', 'sort_order', 'is_active', 'balance_minor', 'created_at', 'updated_at', 'top_up_source_wallet_id', 'top_up_target_minor', 'extra_allocation_minor', 'extra_allocation_months', 'debt', 'debt_installment_minor'], properties: [
    new OA\Property(property: 'id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 100),
    new OA\Property(property: 'currency', type: 'string', enum: ['EUR', 'USD', 'GBP']),
    new OA\Property(property: 'wallet_type', type: 'string', enum: ['standard', 'primary', 'subscriptions', 'cash', 'internal'], default: 'standard'),
    new OA\Property(property: 'allocation_type', type: 'string', enum: ['fixed', 'percentage', 'remainder', 'none'], default: 'none'),
    new OA\Property(property: 'fixed_allocation_minor', type: 'integer', format: 'int64', minimum: 0, maximum: 1000000000000, nullable: true),
    new OA\Property(property: 'allocation_basis_points', type: 'integer', minimum: 0, maximum: 10000, nullable: true),
    new OA\Property(property: 'goal_amount_minor', type: 'integer', format: 'int64', minimum: 0, maximum: 1000000000000, nullable: true),
    new OA\Property(property: 'cap_at_goal', type: 'boolean', default: false),
    new OA\Property(property: 'sort_order', type: 'integer', minimum: 0),
    new OA\Property(property: 'is_active', type: 'boolean', default: true),
    new OA\Property(property: 'balance_minor', type: 'integer', format: 'int64'),
    new OA\Property(property: 'top_up_source_wallet_id', type: 'string', format: 'uuid', nullable: true),
    new OA\Property(property: 'top_up_target_minor', type: 'integer', format: 'int64', minimum: 0, maximum: 1000000000000, nullable: true),
    new OA\Property(property: 'extra_allocation_minor', type: 'integer', format: 'int64', minimum: 0, maximum: 1000000000000, nullable: true),
    new OA\Property(property: 'extra_allocation_months', type: 'array', maxItems: 12, uniqueItems: true, items: new OA\Items(type: 'integer', minimum: 1, maximum: 12), nullable: true),
    new OA\Property(property: 'debt', type: 'object', nullable: true, required: ['lender_wallet_id', 'lender_wallet_name', 'outstanding_minor'], properties: [
        new OA\Property(property: 'lender_wallet_id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'lender_wallet_name', type: 'string'),
        new OA\Property(property: 'outstanding_minor', type: 'integer', format: 'int64'),
    ]),
    new OA\Property(property: 'debt_installment_minor', description: 'Cuota de la deuda pendiente: lo máximo que devuelve cada nómina. Null si no hay deuda o si cualquier ingreso automático puede devolverla.', type: 'integer', format: 'int64', minimum: 1, nullable: true),
    new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
    new OA\Property(property: 'updated_at', type: 'string', format: 'date-time'),
])]
class FlowtWalletSchema {}
