<?php

namespace Platform\Audit\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'AuditEntryActor',
    title: 'Actor de la acción, incluidas cuentas eliminadas',
    type: 'object',
    required: ['id', 'name', 'email'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'name', type: 'string'),
        new OA\Property(property: 'email', type: 'string', format: 'email'),
    ]
)]
class AuditEntryActorSchema {}
