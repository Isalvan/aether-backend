<?php

namespace Zenith\Achievements\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'ZenithAchievementUnlock', type: 'object', required: ['code', 'level', 'threshold', 'reached_on'], properties: [
    new OA\Property(property: 'code', type: 'string'),
    new OA\Property(property: 'level', type: 'integer'),
    new OA\Property(property: 'threshold', type: 'number'),
    new OA\Property(property: 'reached_on', type: 'string', format: 'date', nullable: true),
])]
class AchievementUnlockSchema {}
