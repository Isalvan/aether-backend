<?php

namespace Flowt\Categories\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'FlowtCategory', type: 'object', required: ['id', 'code', 'label', 'kind', 'is_system'], properties: [
    new OA\Property(property: 'id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'code', type: 'string', nullable: true),
    new OA\Property(property: 'label', type: 'string', minLength: 1, maxLength: 50),
    new OA\Property(property: 'kind', type: 'string', enum: ['expense', 'income', 'both']),
    new OA\Property(property: 'is_system', type: 'boolean'),
])]
class FlowtCategorySchema {}
