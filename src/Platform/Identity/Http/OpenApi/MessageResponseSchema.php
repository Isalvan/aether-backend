<?php

namespace Platform\Identity\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'MessageResponse',
    title: 'Respuesta con mensaje simple',
    description: 'Respuesta genérica con mensaje descriptivo utilizada para errores 401, 419 o 429.',
    type: 'object',
    required: ['message'],
    properties: [
        new OA\Property(
            property: 'message',
            type: 'string',
            description: 'Mensaje descriptivo devuelto por el servidor',
            example: 'Unauthenticated.'
        ),
    ]
)]
class MessageResponseSchema {}
