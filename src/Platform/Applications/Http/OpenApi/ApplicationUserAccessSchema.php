<?php

namespace Platform\Applications\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ApplicationUserAccess',
    title: 'Concesión y activación explícitas',
    type: 'object',
    required: ['user', 'granted_at', 'granted_by_user_id', 'activated_at', 'blocked_at'],
    properties: [
        new OA\Property(property: 'user', ref: '#/components/schemas/ApplicationAccessUser'),
        new OA\Property(property: 'granted_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'granted_by_user_id', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'activated_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'blocked_at', description: 'Desde cuándo el administrador le ha quitado la aplicación', type: 'string', format: 'date-time', nullable: true),
    ]
)]
class ApplicationUserAccessSchema {}
