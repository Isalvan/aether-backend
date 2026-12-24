<?php

namespace Platform\Identity\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'AdminInvitation',
    title: 'Invitación administrada',
    type: 'object',
    required: ['id', 'email', 'state', 'invited_by_user_id', 'accepted_by_user_id', 'expires_at', 'accepted_at', 'revoked_at', 'created_at', 'applications'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'email', type: 'string', format: 'email'),
        new OA\Property(property: 'state', description: 'Precedencia: accepted > revoked > expired > pending', type: 'string', enum: ['pending', 'accepted', 'revoked', 'expired']),
        new OA\Property(property: 'invited_by_user_id', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'accepted_by_user_id', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'expires_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'accepted_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'revoked_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'applications', description: 'Claves de las aplicaciones que se conceden y activan al aceptarla', type: 'array', items: new OA\Items(type: 'string')),
    ]
)]
class AdminInvitationSchema {}
