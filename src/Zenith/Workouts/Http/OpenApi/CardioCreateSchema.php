<?php

namespace Zenith\Workouts\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithCardioCreate', type: 'object',
    required: ['activity_type', 'duration_seconds', 'started_at'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid', description: 'Opcional: id generado en la app. Reintentar con el mismo id devuelve lo ya creado; un id de otra cuenta o borrado responde 409.'),
        new OA\Property(property: 'activity_type', type: 'string', enum: ['treadmill', 'running', 'cycling', 'stationary_bike', 'rowing', 'elliptical', 'walking', 'other']),
        new OA\Property(property: 'duration_seconds', type: 'integer', minimum: 1, description: 'Máximo max_workout_hours por 3600 (y 172800 por el esquema).'),
        new OA\Property(property: 'distance_meters', type: 'integer', nullable: true, minimum: 0, maximum: 2147483647),
        new OA\Property(property: 'calories', type: 'integer', nullable: true, minimum: 0, maximum: 2147483647),
        new OA\Property(property: 'average_heart_rate', type: 'integer', nullable: true, minimum: 20, maximum: 260),
        new OA\Property(property: 'steps', type: 'integer', nullable: true, minimum: 0, maximum: 2147483647),
        new OA\Property(property: 'started_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'notes', type: 'string', nullable: true, maxLength: 5000),
        new OA\Property(property: 'name', type: 'string', nullable: true, maxLength: 200, description: 'Sin él, «Cardio: <actividad>».'),
        new OA\Property(property: 'client_id', type: 'string', nullable: true, maxLength: 128, pattern: '^[A-Za-z0-9_-]{1,128}$', description: 'Idempotencia: si ya hay una sesión de la cuenta con este valor, se devuelve con 200 sin crear otra.'),
    ],
)]
class CardioCreateSchema {}
