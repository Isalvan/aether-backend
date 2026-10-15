<?php

namespace Flowt\Subscriptions\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'FlowtSubscription', type: 'object', required: ['id', 'name', 'total_amount_minor', 'user_amount_minor', 'currency', 'frequency', 'start_date', 'payment_day', 'category', 'color', 'is_active', 'cancel_effective_date', 'effectively_active', 'wallet_id', 'wallet_name', 'monthly_equivalent_minor', 'next_charge_date', 'created_at', 'updated_at'], properties: [
    new OA\Property(property: 'id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 100),
    new OA\Property(property: 'total_amount_minor', type: 'integer', format: 'int64', minimum: 0),
    new OA\Property(property: 'user_amount_minor', type: 'integer', format: 'int64', nullable: true, minimum: 0, description: 'Mi parte; null indica que paga el total'),
    new OA\Property(property: 'currency', type: 'string', enum: ['EUR', 'USD', 'GBP']),
    new OA\Property(property: 'frequency', type: 'string', enum: ['monthly', 'quarterly', 'semiannual', 'annual']),
    new OA\Property(property: 'start_date', type: 'string', format: 'date'),
    new OA\Property(property: 'payment_day', type: 'integer', minimum: 1, maximum: 31),
    new OA\Property(property: 'category', type: 'string', enum: ['streaming', 'musica', 'software', 'gaming', 'fitness', 'noticias', 'otros']),
    new OA\Property(property: 'color', type: 'string', pattern: '^#[0-9a-f]{6}$'),
    new OA\Property(property: 'is_active', type: 'boolean'),
    new OA\Property(property: 'cancel_effective_date', type: 'string', format: 'date', nullable: true),
    new OA\Property(property: 'effectively_active', type: 'boolean', description: 'Activa y sin baja efectiva hoy o antes en la zona horaria de la cuenta'),
    new OA\Property(property: 'wallet_id', type: 'string', format: 'uuid', nullable: true),
    new OA\Property(property: 'wallet_name', type: 'string', nullable: true),
    new OA\Property(property: 'monthly_equivalent_minor', type: 'integer', format: 'int64', description: 'Equivalente de esta suscripción, redondeado al medio céntimo hacia arriba'),
    new OA\Property(property: 'next_charge_date', type: 'string', format: 'date', nullable: true, description: 'Desde hoy local, inclusive; null si no es efectivamente activa'),
    new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
    new OA\Property(property: 'updated_at', type: 'string', format: 'date-time'),
])]
#[OA\Schema(schema: 'FlowtSubscriptionResponse', type: 'object', required: ['data'], properties: [
    new OA\Property(property: 'data', ref: '#/components/schemas/FlowtSubscription'),
])]
#[OA\Schema(schema: 'FlowtSubscriptionListResponse', type: 'object', required: ['data', 'meta'], properties: [
    new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/FlowtSubscription')),
    new OA\Property(property: 'meta', type: 'object', required: ['monthly_total_minor', 'yearly_total_minor', 'count_active'], properties: [
        new OA\Property(property: 'monthly_total_minor', type: 'integer', format: 'int64', description: 'Activas en la divisa base: suma en doceavos y un único redondeo final'),
        new OA\Property(property: 'yearly_total_minor', type: 'integer', format: 'int64', description: 'Activas en la divisa base: importe del usuario por cobros al año, sin redondeo'),
        new OA\Property(property: 'count_active', type: 'integer', description: 'Activas de todas las divisas'),
        new OA\Property(property: 'currency', type: 'string', description: 'Divisa base: la de monthly_total_minor y yearly_total_minor'),
        new OA\Property(property: 'totals', type: 'array', description: 'Totales de las activas, separados por divisa', items: new OA\Items(type: 'object', required: ['currency', 'monthly_total_minor', 'yearly_total_minor', 'count_active'], properties: [
            new OA\Property(property: 'currency', type: 'string'),
            new OA\Property(property: 'monthly_total_minor', type: 'integer', format: 'int64'),
            new OA\Property(property: 'yearly_total_minor', type: 'integer', format: 'int64'),
            new OA\Property(property: 'count_active', type: 'integer'),
        ])),
    ]),
])]
#[OA\Schema(schema: 'FlowtSubscriptionUpcomingResponse', type: 'object', required: ['data'], properties: [
    new OA\Property(property: 'data', type: 'array', description: 'Hoy y los siguientes days-1 días. Incluye cada cobro del ciclo; excluye la fecha de baja y posteriores.', items: new OA\Items(type: 'object', required: ['subscription_id', 'name', 'date', 'user_amount_minor', 'currency', 'wallet_id'], properties: [
        new OA\Property(property: 'subscription_id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'name', type: 'string'),
        new OA\Property(property: 'date', type: 'string', format: 'date'),
        new OA\Property(property: 'user_amount_minor', type: 'integer', format: 'int64'),
        new OA\Property(property: 'currency', type: 'string'),
        new OA\Property(property: 'wallet_id', type: 'string', format: 'uuid', nullable: true),
    ])),
])]
class SubscriptionSchema {}
