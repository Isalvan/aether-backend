<?php

namespace Zenith\Workouts\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithWorkoutStart', type: 'object',
    required: [],
    properties: [
        new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 200, description: 'Nombre de rutina o Entrenamiento por defecto.'),
        new OA\Property(property: 'routine_id', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'started_at', type: 'string', format: 'date-time'),
    ],
    description: 'Inicio no futuro ni anterior a max_workout_hours; precarga opción principal y series sin repeticiones.',
)]
class WorkoutStartSchema {}
