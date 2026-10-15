<?php

namespace Flowt\Categories\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'FlowtCategoryResponse', type: 'object', required: ['data'], properties: [new OA\Property(property: 'data', ref: '#/components/schemas/FlowtCategory')])]
class FlowtCategoryResponseSchema {}
