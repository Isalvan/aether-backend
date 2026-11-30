<?php

namespace Zenith\Achievements\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'ZenithAchievementGranted', type: 'object', required: ['level', 'achieved_at'], properties: [
    new OA\Property(property: 'level', type: 'integer'),
    new OA\Property(property: 'achieved_at', type: 'string', format: 'date-time', description: 'Cuándo lo guardó la sincronización'),
])]
class AchievementGrantedSchema {}
