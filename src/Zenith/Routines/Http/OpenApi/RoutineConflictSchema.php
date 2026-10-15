<?php

namespace Zenith\Routines\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithRoutineConflict', type: 'object',
    required: ['message', 'data'],
    properties: [
        new OA\Property(property: 'message', type: 'string'),
        new OA\Property(property: 'data', type: 'object', required: ['current_version'], properties: [new OA\Property(property: 'current_version', type: 'integer')]),
    ],
)]
class RoutineConflictSchema {}
