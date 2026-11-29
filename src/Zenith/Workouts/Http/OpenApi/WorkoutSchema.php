<?php

namespace Zenith\Workouts\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithWorkout', type: 'object',
    required: ['id', 'session_type', 'status', 'name', 'notes', 'effort_scale', 'routine_id', 'routine_name', 'client_id', 'started_at', 'completed_at', 'cancelled_at', 'local_date', 'version', 'duration_seconds', 'total_volume_kg', 'completed_sets_count', 'exercises', 'cardio', 'created_at', 'updated_at'],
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
        new OA\Property(property: 'status', type: 'string', enum: ['in_progress', 'completed', 'cancelled']),
        new OA\Property(property: 'notes', type: 'string', nullable: true),
        new OA\Property(property: 'effort_scale', type: 'string', enum: ['rpe', 'rir']),
        new OA\Property(property: 'routine_id', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'routine_name', type: 'string', nullable: true),
        new OA\Property(property: 'client_id', type: 'string', nullable: true),
        new OA\Property(property: 'cancelled_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'version', type: 'integer', minimum: 1),
        new OA\Property(property: 'exercises', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithWorkoutExercise')),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time'),
    ],
)]
class WorkoutSchema {}
