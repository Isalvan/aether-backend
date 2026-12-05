<?php

namespace Zenith\Push\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'ZenithPushSubscriptionInput', type: 'object', required: ['endpoint', 'keys'], description: 'PushSubscription.toJSON() del navegador', properties: [
    new OA\Property(property: 'endpoint', type: 'string', format: 'uri', maxLength: 2000, description: 'URL HTTPS en el puerto 443 de un proveedor Web Push admitido'),
    new OA\Property(property: 'keys', type: 'object', required: ['p256dh', 'auth'], properties: [
        new OA\Property(property: 'p256dh', type: 'string', description: 'Punto P-256 sin comprimir en base64url'),
        new OA\Property(property: 'auth', type: 'string', description: 'Secreto de autenticación en base64url'),
    ]),
    new OA\Property(property: 'user_agent', type: 'string', nullable: true, description: 'Se guardan los primeros 300 caracteres'),
])]
#[OA\Schema(schema: 'ZenithPushSubscription', type: 'object', properties: [
    new OA\Property(property: 'id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'user_agent', type: 'string', nullable: true),
    new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
    new OA\Property(property: 'updated_at', type: 'string', format: 'date-time'),
])]
#[OA\Schema(schema: 'ZenithPushResult', type: 'object', properties: [
    new OA\Property(property: 'sent', type: 'integer'),
    new OA\Property(property: 'failed', type: 'integer'),
    new OA\Property(property: 'removed', type: 'integer', description: 'Suscripciones borradas por respuesta 404/410 o por endpoint no admitido'),
])]
class PushSchemas {}
