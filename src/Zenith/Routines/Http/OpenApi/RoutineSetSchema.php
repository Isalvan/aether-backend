<?php

namespace Zenith\Routines\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithRoutineSet', type: 'object',
    required: ['id', 'position', 'set_type', 'set_kind', 'planned_drops', 'target_weight_kg', 'target_reps', 'target_rpe', 'rest_seconds', 'entry', 'drops'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'position', type: 'integer', minimum: 0, readOnly: true),
        new OA\Property(property: 'set_type', type: 'string', enum: ['W', 'R', 'F'], default: 'R'),
        new OA\Property(property: 'set_kind', type: 'string', enum: ['normal', 'dropset'], default: 'normal'),
        new OA\Property(property: 'planned_drops', type: 'integer', minimum: 0, maximum: 14, default: 0, description: 'Solo dropset admite descensos; dropset no admite W. Límite configurable.'),
        new OA\Property(property: 'target_weight_kg', type: 'number', nullable: true, minimum: 0, maximum: 99999.99),
        new OA\Property(property: 'target_reps', type: 'integer', nullable: true, minimum: 1, maximum: 32767),
        new OA\Property(property: 'target_rpe', type: 'number', nullable: true, minimum: 1, maximum: 10),
        new OA\Property(property: 'rest_seconds', type: 'integer', nullable: true, minimum: 0, maximum: 3600),
        new OA\Property(property: 'entry', ref: '#/components/schemas/ZenithRoutineSetEntry', nullable: true, description: 'Valores tal como se escribieron en la aplicación (por ejemplo «8-10»). Los campos numéricos son su interpretación.'),
        new OA\Property(property: 'drops', type: 'array', nullable: true, maxItems: 14, items: new OA\Items(ref: '#/components/schemas/ZenithRoutineSetEntry'), description: 'Objetivos de cada descenso. Si se envía, fija planned_drops (que debe coincidir si también se envía) y solo admite dropset.'),
    ],
)]
class RoutineSetSchema {}
