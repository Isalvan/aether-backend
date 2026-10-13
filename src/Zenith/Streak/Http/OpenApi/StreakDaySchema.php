<?php

namespace Zenith\Streak\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'ZenithStreakDay', type: 'object', required: ['date', 'trained', 'protected', 'future'], properties: [
    new OA\Property(property: 'date', type: 'string', format: 'date'),
    new OA\Property(property: 'trained', type: 'boolean'),
    new OA\Property(property: 'protected', type: 'boolean'),
    new OA\Property(property: 'future', type: 'boolean'),
])]
class StreakDaySchema {}
