<?php

namespace Zenith\Workouts\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithWorkoutSummary', type: 'object',
    required: ['id', 'session_type', 'name', 'local_date', 'started_at', 'completed_at', 'duration_seconds', 'total_volume_kg', 'completed_sets_count', 'exercises_count', 'cardio', 'routine_id', 'routine_name', 'client_id', 'version', 'updated_at'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'session_type', type: 'string', enum: ['strength', 'cardio']),
        new OA\Property(property: 'name', type: 'string'),
        new OA\Property(property: 'local_date', type: 'string', format: 'date'),
        new OA\Property(property: 'started_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'completed_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'duration_seconds', type: 'integer', nullable: true),
        new OA\Property(property: 'total_volume_kg', type: 'number'),
        new OA\Property(property: 'completed_sets_count', type: 'integer'),
        new OA\Property(property: 'cardio', ref: '#/components/schemas/ZenithCardio', nullable: true),
        new OA\Property(property: 'exercises_count', type: 'integer'),
        new OA\Property(property: 'routine_id', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'routine_name', type: 'string', nullable: true),
        new OA\Property(property: 'client_id', type: 'string', nullable: true),
        new OA\Property(property: 'version', type: 'integer', minimum: 1),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time'),
    ],
)]
class WorkoutSummarySchema {}
