<?php

namespace Flowt\Banks\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'FlowtBank', type: 'object', required: ['id', 'name', 'catalog_key', 'currency', 'is_active', 'anchor_balance_minor', 'anchored_at', 'last_offset_minor', 'estimated_balance_minor', 'movements_since_anchor', 'created_at', 'updated_at'], properties: [
    new OA\Property(property: 'id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'name', type: 'string'),
    new OA\Property(property: 'catalog_key', type: 'string', nullable: true),
    new OA\Property(property: 'currency', type: 'string'),
    new OA\Property(property: 'is_active', type: 'boolean'),
    new OA\Property(property: 'anchor_balance_minor', type: 'integer', format: 'int64', nullable: true),
    new OA\Property(property: 'anchored_at', type: 'string', format: 'date-time', nullable: true),
    new OA\Property(property: 'last_offset_minor', type: 'integer', format: 'int64', nullable: true),
    new OA\Property(property: 'estimated_balance_minor', type: 'integer', format: 'int64', nullable: true, description: 'Ancla más ingresos y menos gastos contabilizados posteriores. Excluye ingresos con asientos a efectivo, transferencias y ajustes.'),
    new OA\Property(property: 'movements_since_anchor', type: 'integer', description: 'Cuenta los mismos movimientos que la estimación; cero sin ancla'),
    new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
    new OA\Property(property: 'updated_at', type: 'string', format: 'date-time'),
])]
#[OA\Schema(schema: 'FlowtBankResponse', type: 'object', required: ['data'], properties: [
    new OA\Property(property: 'data', ref: '#/components/schemas/FlowtBank'),
])]
#[OA\Schema(schema: 'FlowtBankList', type: 'object', required: ['data', 'meta'], properties: [
    new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/FlowtBank')),
    new OA\Property(property: 'meta', type: 'object', required: ['total_estimated_minor', 'missing_anchor_count', 'wallets_total_minor', 'difference_minor'], properties: [
        new OA\Property(property: 'total_estimated_minor', type: 'integer', format: 'int64', description: 'Suma de estimados disponibles de los bancos activos, sin conversión de divisas'),
        new OA\Property(property: 'missing_anchor_count', type: 'integer'),
        new OA\Property(property: 'wallets_total_minor', type: 'integer', format: 'int64', description: 'Saldos de carteras activas que no son de efectivo en la divisa base'),
        new OA\Property(property: 'difference_minor', type: 'integer', format: 'int64', nullable: true, description: 'Estimados menos carteras; null si hay algún banco sin ancla'),
    ]),
])]
class BankSchema {}
