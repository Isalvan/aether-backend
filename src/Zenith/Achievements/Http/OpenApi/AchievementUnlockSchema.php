<?php

namespace Zenith\Achievements\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'ZenithAchievementUnlock', type: 'object', required: ['code', 'level', 'tier'], properties: [
    new OA\Property(property: 'code', type: 'string'),
    new OA\Property(property: 'level', type: 'integer'),
    new OA\Property(property: 'tier', type: 'number'),
])]
class AchievementUnlockSchema {}
