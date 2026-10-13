<?php

namespace Flowt\Categories\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'FlowtCategoryList', type: 'object', required: ['data'], properties: [
    new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/FlowtCategory')),
])]
class FlowtCategoryListSchema {}
