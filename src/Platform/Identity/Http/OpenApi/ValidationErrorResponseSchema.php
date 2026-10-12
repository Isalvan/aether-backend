<?php

namespace Platform\Identity\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ValidationErrorResponse',
    title: 'Error de validación',
    description: 'Respuesta estándar de fallo de validación de Laravel (código HTTP 422).',
    type: 'object',
    required: ['message', 'errors'],
    properties: [
        new OA\Property(
            property: 'message',
            type: 'string',
            description: 'Mensaje general de error de validación',
            example: 'Los datos de invitación no son válidos.'
        ),
        new OA\Property(
            property: 'errors',
            type: 'object',
            description: 'Mapa de listas de mensajes de error asociadas a cada campo inválido',
            additionalProperties: new OA\AdditionalProperties(
                type: 'array',
                items: new OA\Items(type: 'string')
            ),
            example: [
                'invitation_token' => ['Los datos de invitación no son válidos.'],
            ]
        ),
    ]
)]
class ValidationErrorResponseSchema {}
