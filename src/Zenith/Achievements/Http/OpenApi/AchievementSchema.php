<?php

namespace Zenith\Achievements\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'ZenithAchievement', type: 'object', required: ['code', 'name', 'metric', 'value', 'tiers', 'level', 'next_tier', 'unlocked'], properties: [
    new OA\Property(property: 'code', type: 'string'),
    new OA\Property(property: 'name', type: 'string'),
    new OA\Property(property: 'metric', type: 'string', enum: ['sessions_total', 'max_session_volume_kg', 'max_weight_lifted_kg', 'completed_sets_total', 'weekly_streak_best', 'personal_bests_beaten']),
    new OA\Property(property: 'value', type: 'number'),
    new OA\Property(property: 'tiers', type: 'array', items: new OA\Items(type: 'number')),
    new OA\Property(property: 'level', type: 'integer'),
    new OA\Property(property: 'next_tier', type: 'number', nullable: true),
    new OA\Property(property: 'unlocked', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithAchievementGranted')),
])]
class AchievementSchema {}
