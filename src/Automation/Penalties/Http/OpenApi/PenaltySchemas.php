<?php

namespace Automation\Penalties\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'AutomationPenaltyRuleInput', type: 'object', properties: [
    new OA\Property(property: 'enabled', type: 'boolean', default: false),
    new OA\Property(property: 'amount_minor', type: 'integer', minimum: 1, maximum: 100000, default: 1000),
    new OA\Property(property: 'currency', type: 'string', pattern: '^[A-Z]{3}$', default: 'EUR'),
    new OA\Property(property: 'source_wallet_id', type: 'string', format: 'uuid', nullable: true),
    new OA\Property(property: 'target_wallet_id', type: 'string', format: 'uuid', nullable: true),
])]
#[OA\Schema(schema: 'AutomationPenaltyRule', type: 'object', properties: [
    new OA\Property(property: 'enabled', type: 'boolean'),
    new OA\Property(property: 'amount_minor', type: 'integer'),
    new OA\Property(property: 'currency', type: 'string'),
    new OA\Property(property: 'source_wallet_id', type: 'string', format: 'uuid', nullable: true),
    new OA\Property(property: 'target_wallet_id', type: 'string', format: 'uuid', nullable: true),
    new OA\Property(property: 'activated_at', type: 'string', format: 'date-time', nullable: true),
    new OA\Property(property: 'activation_week_start', type: 'string', format: 'date', nullable: true),
])]
#[OA\Schema(schema: 'AutomationPenaltyRuleResponse', type: 'object', properties: [
    new OA\Property(property: 'data', ref: '#/components/schemas/AutomationPenaltyRule'),
])]
#[OA\Schema(schema: 'AutomationPenalty', type: 'object', properties: [
    new OA\Property(property: 'id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'week_start', type: 'string', format: 'date'),
    new OA\Property(property: 'unit', type: 'integer', minimum: 1, maximum: 7),
    new OA\Property(property: 'amount_minor', type: 'integer'),
    new OA\Property(property: 'currency', type: 'string'),
    new OA\Property(property: 'source_wallet_id', type: 'string', format: 'uuid', nullable: true),
    new OA\Property(property: 'target_wallet_id', type: 'string', format: 'uuid', nullable: true),
    new OA\Property(property: 'status', type: 'string', enum: ['requested', 'posted', 'refund_requested', 'refunded', 'rejected', 'skipped', 'imported']),
    new OA\Property(property: 'rejection_reason', type: 'string', nullable: true),
    new OA\Property(property: 'transaction_id', type: 'string', format: 'uuid', nullable: true),
    new OA\Property(property: 'requested_at', type: 'string', format: 'date-time', nullable: true),
    new OA\Property(property: 'posted_at', type: 'string', format: 'date-time', nullable: true),
    new OA\Property(property: 'refund_requested_at', type: 'string', format: 'date-time', nullable: true),
    new OA\Property(property: 'refunded_at', type: 'string', format: 'date-time', nullable: true),
])]
#[OA\Schema(schema: 'AutomationPenaltiesResponse', type: 'object', properties: [
    new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/AutomationPenalty')),
    new OA\Property(property: 'meta', ref: '#/components/schemas/PaginationMeta'),
])]
class PenaltySchemas {}
