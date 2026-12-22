<?php

namespace Platform\Identity\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'AdminInvitationCreateRequest',
    title: 'Crear invitación',
    type: 'object',
    required: ['email'],
    properties: [
        new OA\Property(property: 'email', type: 'string', format: 'email', maxLength: 255),
        new OA\Property(property: 'expires_in_days', description: 'Días de validez; por defecto se usa platform.invitations.ttl_days (7)', type: 'integer', minimum: 1, maximum: 30),
        new OA\Property(property: 'applications', description: 'Claves de aplicaciones del catálogo que se conceden y activan al aceptar la invitación', type: 'array', items: new OA\Items(type: 'string'), maxItems: 20),
    ]
)]
class AdminInvitationCreateRequestSchema {}
