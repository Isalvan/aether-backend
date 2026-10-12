<?php

namespace Platform\Identity\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'AccountIdentity',
    title: 'Identidad externa vinculada',
    description: 'Información de la identidad de la cuenta propia; no incluye el identificador del proveedor.',
    type: 'object',
    required: ['provider', 'provider_email', 'linked_at', 'last_used_at'],
    properties: [
        new OA\Property(property: 'provider', type: 'string', enum: ['google']),
        new OA\Property(property: 'provider_email', type: 'string', format: 'email', nullable: true),
        new OA\Property(property: 'linked_at', type: 'string', format: 'date-time', description: 'Fecha de vinculación en ISO 8601'),
        new OA\Property(property: 'last_used_at', type: 'string', format: 'date-time', nullable: true, description: 'Último acceso con esta identidad en ISO 8601'),
    ],
)]
class AccountIdentitySchema {}
