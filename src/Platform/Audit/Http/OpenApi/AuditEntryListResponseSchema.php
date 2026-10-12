<?php

namespace Platform\Audit\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'AuditEntryListResponse',
    title: 'Listado de auditoría',
    type: 'object',
    required: ['data', 'meta'],
    properties: [
        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/AuditEntry')),
        new OA\Property(property: 'meta', ref: '#/components/schemas/PaginationMeta'),
    ]
)]
class AuditEntryListResponseSchema {}
