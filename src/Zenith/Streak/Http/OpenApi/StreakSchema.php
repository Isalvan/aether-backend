<?php

namespace Zenith\Streak\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'ZenithStreak', type: 'object', required: ['today', 'weekly_goal', 'current_days', 'current_weeks', 'best_weeks', 'current_week'], properties: [
    new OA\Property(property: 'today', type: 'string', format: 'date'),
    new OA\Property(property: 'weekly_goal', type: 'integer'),
    new OA\Property(property: 'current_days', type: 'integer'),
    new OA\Property(property: 'current_weeks', type: 'integer'),
    new OA\Property(property: 'best_weeks', type: 'integer'),
    new OA\Property(property: 'current_week', ref: '#/components/schemas/ZenithStreakWeek'),
])]
class StreakSchema {}
