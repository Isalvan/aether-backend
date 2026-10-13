<?php

namespace Flowt\Wallets\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'FlowtWalletUpdate', type: 'object', description: 'Campos opcionales. La divisa solo se acepta si coincide con la actual. Las reglas de aportación se comprueban sobre el estado resultante.', properties: [
    new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 100),
    new OA\Property(property: 'currency', type: 'string', enum: ['EUR', 'USD', 'GBP']),
    new OA\Property(property: 'wallet_type', type: 'string', enum: ['standard', 'primary', 'subscriptions', 'cash', 'internal'], default: 'standard'),
    new OA\Property(property: 'allocation_type', type: 'string', enum: ['fixed', 'percentage', 'remainder', 'none'], default: 'none'),
    new OA\Property(property: 'fixed_allocation_minor', type: 'integer', format: 'int64', minimum: 0, maximum: 1000000000000, nullable: true),
    new OA\Property(property: 'allocation_basis_points', type: 'integer', minimum: 0, maximum: 10000, nullable: true),
    new OA\Property(property: 'goal_amount_minor', type: 'integer', format: 'int64', minimum: 0, maximum: 1000000000000, nullable: true),
    new OA\Property(property: 'cap_at_goal', type: 'boolean', default: false),
    new OA\Property(property: 'is_active', type: 'boolean', default: true),
    new OA\Property(property: 'top_up_source_wallet_id', description: 'Otra cartera propia, activa, no eliminada y de la misma divisa, o null.', type: 'string', format: 'uuid', nullable: true),
    new OA\Property(property: 'top_up_target_minor', description: 'Mínimo de saldo al subsanar.', type: 'integer', format: 'int64', minimum: 0, maximum: 1000000000000, nullable: true),
    new OA\Property(property: 'extra_allocation_minor', description: 'Aportación extra al repartir automáticamente una nómina.', type: 'integer', format: 'int64', minimum: 0, maximum: 1000000000000, nullable: true),
    new OA\Property(property: 'extra_allocation_months', type: 'array', maxItems: 12, uniqueItems: true, items: new OA\Items(type: 'integer', minimum: 1, maximum: 12), nullable: true),
])]
class FlowtWalletUpdateSchema {}
