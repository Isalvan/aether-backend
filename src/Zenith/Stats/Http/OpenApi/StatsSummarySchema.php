<?php

namespace Zenith\Stats\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithStatsSummary', type: 'object',
    required: ['workouts_count', 'strength_count', 'cardio_count', 'training_days_count', 'total_volume_kg', 'completed_sets_count', 'effective_sets_count', 'total_duration_seconds', 'cardio_distance_meters', 'by_muscle', 'by_week'],
    properties: [
        new OA\Property(property: 'workouts_count', type: 'integer'),
        new OA\Property(property: 'strength_count', type: 'integer'),
        new OA\Property(property: 'cardio_count', type: 'integer'),
        new OA\Property(property: 'training_days_count', type: 'integer'),
        new OA\Property(property: 'completed_sets_count', type: 'integer'),
        new OA\Property(property: 'effective_sets_count', type: 'integer'),
        new OA\Property(property: 'total_duration_seconds', type: 'integer'),
        new OA\Property(property: 'cardio_distance_meters', type: 'integer'),
        new OA\Property(property: 'total_volume_kg', type: 'number'),
        new OA\Property(property: 'by_muscle', type: 'array', items: new OA\Items(type: 'object', properties: [new OA\Property(property: 'muscle_code', type: 'string'), new OA\Property(property: 'effective_sets_count', type: 'integer'), new OA\Property(property: 'volume_kg', type: 'number')])),
        new OA\Property(property: 'by_week', type: 'array', items: new OA\Items(type: 'object', properties: [new OA\Property(property: 'week_start', type: 'string', format: 'date', description: 'Lunes local de la semana.'), new OA\Property(property: 'workouts_count', type: 'integer'), new OA\Property(property: 'training_days_count', type: 'integer'), new OA\Property(property: 'total_volume_kg', type: 'number')])),
    ],
)]
class StatsSummarySchema {}
