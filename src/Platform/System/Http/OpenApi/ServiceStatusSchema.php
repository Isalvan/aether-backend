<?php

namespace Platform\System\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ServiceStatus',
    title: 'Estado del servicio',
    description: 'Estado de conectividad y diagnóstico de un servicio de infraestructura.',
    type: 'object',
    required: ['status'],
    properties: [
        new OA\Property(
            property: 'status',
            type: 'string',
            description: 'Resultado de la comprobación (ok o error)',
            example: 'ok'
        ),
        new OA\Property(
            property: 'driver',
            type: 'string',
            description: 'Controlador utilizado por el servicio',
            example: 'postgresql'
        ),
        new OA\Property(
            property: 'message',
            type: 'string',
            description: 'Mensaje descriptivo en caso de error de conexión',
            example: 'Connection timed out'
        ),
    ]
)]
class ServiceStatusSchema {}
