<?php

namespace Platform\Identity\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'AdminInvitationCreateResponse',
    title: 'Invitación creada y token de un solo uso',
    type: 'object',
    required: ['invitation', 'token'],
    properties: [
        new OA\Property(property: 'invitation', ref: '#/components/schemas/AdminInvitation'),
        new OA\Property(property: 'token', description: 'Token en claro; solo se entrega al crear la invitación', type: 'string'),
    ]
)]
class AdminInvitationCreateResponseSchema {}
