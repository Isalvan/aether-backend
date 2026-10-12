<?php

namespace Platform\Events\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'OutboxTestRequest',
    title: 'Solicitud del evento de prueba',
    type: 'object',
    properties: [
        new OA\Property(property: 'fail_for_seconds', description: 'Duración del fallo simulado del consumidor, en segundos', type: 'integer', minimum: 0, maximum: 600, default: 0),
    ]
)]
class OutboxTestRequestSchema {}
