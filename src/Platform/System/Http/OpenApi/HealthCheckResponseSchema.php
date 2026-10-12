<?php

namespace Platform\System\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'HealthCheckResponse',
    title: 'Respuesta de salud del sistema',
    description: 'Diagnóstico general del backend y estado de conectividad con servicios de soporte.',
    type: 'object',
    required: ['status', 'timestamp', 'services'],
    properties: [
        new OA\Property(
            property: 'status',
            type: 'string',
            description: 'Estado global del backend: ok o error',
            example: 'ok'
        ),
        new OA\Property(
            property: 'timestamp',
            type: 'string',
            format: 'date-time',
            description: 'Instante ISO 8601 de la comprobación',
            example: '2026-10-12T15:00:00+00:00'
        ),
        new OA\Property(
            property: 'version',
            type: 'string',
            description: 'Versión desplegada del backend',
            example: '1.0.0'
        ),
        new OA\Property(
            property: 'services',
            type: 'object',
            description: 'Detalle de conectividad por servicio de infraestructura',
            required: ['database', 'redis', 'rabbitmq'],
            properties: [
                new OA\Property(
                    property: 'database',
                    ref: '#/components/schemas/ServiceStatus',
                    description: 'Estado de la conexión a PostgreSQL'
                ),
                new OA\Property(
                    property: 'redis',
                    ref: '#/components/schemas/ServiceStatus',
                    description: 'Estado de la conexión a Redis'
                ),
                new OA\Property(
                    property: 'rabbitmq',
                    ref: '#/components/schemas/ServiceStatus',
                    description: 'Estado de la conexión a RabbitMQ'
                ),
            ]
        ),
    ]
)]
class HealthCheckResponseSchema {}
