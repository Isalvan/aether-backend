<?php

namespace Zenith\Achievements\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'ZenithAchievementsSeenMap', type: 'object', maxProperties: 500, description: 'Código del logro (^[a-z0-9_-]{1,100}$) → nivel ya celebrado (1 a 1000)',
    additionalProperties: new OA\AdditionalProperties(type: 'integer', minimum: 1, maximum: 1000), example: ['constancia_semanas' => 3, 'fuerza_banca' => 1])]
#[OA\Schema(schema: 'ZenithAchievementsSeen', type: 'object', required: ['seen'], properties: [
    new OA\Property(property: 'seen', nullable: true, allOf: [new OA\Schema(ref: '#/components/schemas/ZenithAchievementsSeenMap')], description: 'null si nunca se ha guardado'),
])]
class AchievementsSeenSchema {}
