<?php

namespace Zenith\Routines\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'ZenithRoutineSetEntry', type: 'object', description: 'Texto de hasta 20 caracteres o null.', properties: [
    new OA\Property(property: 'weight', type: 'string', nullable: true, maxLength: 20),
    new OA\Property(property: 'reps', type: 'string', nullable: true, maxLength: 20),
    new OA\Property(property: 'rpe', type: 'string', nullable: true, maxLength: 20),
    new OA\Property(property: 'target_rpe', type: 'string', nullable: true, maxLength: 20),
], additionalProperties: false)]
class RoutineSetEntrySchema {}
