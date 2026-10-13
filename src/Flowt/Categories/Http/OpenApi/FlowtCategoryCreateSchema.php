<?php

namespace Flowt\Categories\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'FlowtCategoryCreate', type: 'object', description: 'Etiqueta recortada, sin caracteres de control y única por cuenta sin distinguir mayúsculas.', required: ['label', 'kind'], properties: [
    new OA\Property(property: 'label', type: 'string', minLength: 1, maxLength: 50),
    new OA\Property(property: 'kind', type: 'string', enum: ['expense', 'income', 'both']),
])]
class FlowtCategoryCreateSchema {}
