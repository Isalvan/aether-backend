<?php

namespace Platform\Audit\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'AuditEntry',
    title: 'Entrada inmutable de auditoría',
    type: 'object',
    required: ['id', 'action', 'result', 'actor_type', 'actor_user_id', 'actor', 'target_type', 'target_id', 'metadata', 'ip_address', 'created_at'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'action', type: 'string'),
        new OA\Property(property: 'result', type: 'string', enum: ['success', 'failure']),
        new OA\Property(property: 'actor_type', type: 'string', enum: ['user', 'system']),
        new OA\Property(property: 'actor_user_id', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'actor', ref: '#/components/schemas/AuditEntryActor', nullable: true),
        new OA\Property(property: 'target_type', type: 'string', nullable: true),
        new OA\Property(property: 'target_id', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'metadata', description: 'Contexto mínimo de la acción, sin secretos', type: 'object', additionalProperties: true),
        new OA\Property(property: 'ip_address', type: 'string', nullable: true),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
    ]
)]
class AuditEntrySchema {}
