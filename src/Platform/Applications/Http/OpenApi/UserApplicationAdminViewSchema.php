<?php

namespace Platform\Applications\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'UserApplicationAdminView',
    title: 'Estado del catálogo para una cuenta',
    type: 'object',
    required: ['application', 'available', 'activated', 'granted_at', 'activated_at'],
    properties: [
        new OA\Property(property: 'application', ref: '#/components/schemas/ApplicationAdminSummary'),
        new OA\Property(property: 'available', type: 'boolean'),
        new OA\Property(property: 'activated', description: 'Una activación explícita se conserva aunque la aplicación no esté disponible', type: 'boolean'),
        new OA\Property(property: 'granted_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'activated_at', type: 'string', format: 'date-time', nullable: true),
    ]
)]
class UserApplicationAdminViewSchema {}
