<?php

namespace Platform\Identity\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'GoogleAuthResult',
    title: 'Resultado de Google en la URL de retorno',
    description: 'Parámetros de consulta del retorno 302, sin datos personales. google=ok incluye action; google=error incluye code.',
    type: 'object',
    required: ['google'],
    properties: [
        new OA\Property(property: 'google', type: 'string', enum: ['ok', 'error']),
        new OA\Property(property: 'action', type: 'string', enum: ['login', 'registered', 'linked', 'reauthenticated'], description: 'Solo en caso de éxito'),
        new OA\Property(property: 'code', type: 'string', enum: ['unauthenticated', 'not_configured', 'not_allowed', 'email_not_verified', 'already_linked', 'reauth_mismatch', 'provider_error'], description: 'Solo en caso de error'),
    ],
)]
class GoogleAuthResultSchema {}
