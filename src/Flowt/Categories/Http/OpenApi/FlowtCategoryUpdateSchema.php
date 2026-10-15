<?php

namespace Flowt\Categories\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'FlowtCategoryUpdate', type: 'object', description: 'Campos opcionales; el tipo no puede cambiar si algún movimiento usa la categoría.', properties: [
    new OA\Property(property: 'label', type: 'string', minLength: 1, maxLength: 50),
    new OA\Property(property: 'kind', type: 'string', enum: ['expense', 'income', 'both']),
])]
class FlowtCategoryUpdateSchema {}
