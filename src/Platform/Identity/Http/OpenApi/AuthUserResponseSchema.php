<?php

namespace Platform\Identity\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'AuthUserResponse',
    title: 'Respuesta con usuario',
    description: 'Cuerpo de respuesta JSON que contiene el objeto del usuario autenticado.',
    type: 'object',
    required: ['user'],
    properties: [
        new OA\Property(
            property: 'user',
            ref: '#/components/schemas/AuthUser',
            description: 'Datos del usuario autenticado'
        ),
    ]
)]
class AuthUserResponseSchema {}
