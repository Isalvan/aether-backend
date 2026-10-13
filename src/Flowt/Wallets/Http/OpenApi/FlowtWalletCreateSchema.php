<?php

namespace Flowt\Wallets\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'FlowtWalletCreate', type: 'object', description: 'Importes enteros en unidades mínimas. fixed requiere solo fixed_allocation_minor; percentage solo allocation_basis_points; none y remainder no admiten ninguno. La divisa predeterminada es la primera de la configuración.', required: ['name'], properties: [
    new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 100),
    new OA\Property(property: 'currency', type: 'string', enum: ['EUR', 'USD', 'GBP']),
    new OA\Property(property: 'wallet_type', type: 'string', enum: ['standard', 'primary', 'subscriptions', 'cash', 'internal'], default: 'standard'),
    new OA\Property(property: 'allocation_type', type: 'string', enum: ['fixed', 'percentage', 'remainder', 'none'], default: 'none'),
    new OA\Property(property: 'fixed_allocation_minor', type: 'integer', format: 'int64', minimum: 0, maximum: 1000000000000, nullable: true),
    new OA\Property(property: 'allocation_basis_points', type: 'integer', minimum: 0, maximum: 10000, nullable: true),
    new OA\Property(property: 'goal_amount_minor', type: 'integer', format: 'int64', minimum: 0, maximum: 1000000000000, nullable: true),
    new OA\Property(property: 'cap_at_goal', type: 'boolean', default: false),
    new OA\Property(property: 'top_up_source_wallet_id', description: 'Otra cartera propia, activa, no eliminada y de la misma divisa; null permite elegir por preferencia resto, principal y primera.', type: 'string', format: 'uuid', nullable: true),
    new OA\Property(property: 'top_up_target_minor', description: 'Mínimo de saldo al subsanar.', type: 'integer', format: 'int64', minimum: 0, maximum: 1000000000000, nullable: true),
    new OA\Property(property: 'extra_allocation_minor', description: 'Aportación extra al repartir automáticamente una nómina.', type: 'integer', format: 'int64', minimum: 0, maximum: 1000000000000, nullable: true),
    new OA\Property(property: 'extra_allocation_months', description: 'Meses en hora local; como máximo una aplicación contabilizada por cartera y mes.', type: 'array', maxItems: 12, uniqueItems: true, items: new OA\Items(type: 'integer', minimum: 1, maximum: 12), nullable: true),
])]
class FlowtWalletCreateSchema {}
