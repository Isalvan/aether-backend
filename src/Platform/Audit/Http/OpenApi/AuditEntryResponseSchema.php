<?php

namespace Platform\Audit\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'AuditEntryResponse',
    title: 'Detalle de auditoría',
    type: 'object',
    required: ['entry'],
    properties: [new OA\Property(property: 'entry', ref: '#/components/schemas/AuditEntry')]
)]
class AuditEntryResponseSchema {}
