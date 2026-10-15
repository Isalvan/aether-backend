<?php

namespace Flowt\Subscriptions\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'FlowtSubscriptionEditableFields', type: 'object', properties: [
    new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 100),
    new OA\Property(property: 'total_amount_minor', type: 'integer', format: 'int64', minimum: 0, maximum: 1000000000000, description: 'Entero JSON estricto; no cadenas, decimales, booleanos ni notación exponencial'),
    new OA\Property(property: 'user_amount_minor', type: 'integer', format: 'int64', minimum: 0, nullable: true, description: 'Mi parte, como entero JSON estricto no superior al total; null indica total'),
    new OA\Property(property: 'currency', type: 'string', enum: ['EUR', 'USD', 'GBP'], description: 'Por defecto base_currency de Flowt; PATCH solo admite la divisa actual'),
    new OA\Property(property: 'frequency', type: 'string', enum: ['monthly', 'quarterly', 'semiannual', 'annual']),
    new OA\Property(property: 'start_date', type: 'string', format: 'date', description: 'Por defecto hoy en la zona horaria del usuario; ancla el mes del ciclo'),
    new OA\Property(property: 'payment_day', type: 'integer', minimum: 1, maximum: 31, description: 'Por defecto día de start_date en el alta; se recorta al último día de meses cortos'),
    new OA\Property(property: 'category', type: 'string', enum: ['streaming', 'musica', 'software', 'gaming', 'fitness', 'noticias', 'otros']),
    new OA\Property(property: 'color', type: 'string', pattern: '^#[0-9a-f]{6}$', default: '#8b5cf6'),
    new OA\Property(property: 'is_active', type: 'boolean', default: true),
    new OA\Property(property: 'wallet_id', type: 'string', format: 'uuid', nullable: true, description: 'Cartera propia, activa y de la misma divisa. Un alta sin cartera se asocia a la de suscripciones si existe o se necesita crearla.'),
])]
#[OA\Schema(schema: 'FlowtCreateSubscriptionRequest', type: 'object', required: ['name', 'total_amount_minor', 'frequency', 'category'], allOf: [new OA\Schema(ref: '#/components/schemas/FlowtSubscriptionEditableFields')])]
#[OA\Schema(schema: 'FlowtUpdateSubscriptionRequest', type: 'object', allOf: [new OA\Schema(ref: '#/components/schemas/FlowtSubscriptionEditableFields')], properties: [
    new OA\Property(property: 'cancel_effective_date', type: 'string', format: 'date', nullable: true, description: 'Baja efectiva a partir de esta fecha local; null retira la baja'),
])]
class SubscriptionRequestSchema {}
