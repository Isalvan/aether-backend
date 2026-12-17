<?php

namespace Zenith\Workouts\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithWorkoutLog', type: 'object',
    required: ['name', 'exercises', 'started_at', 'completed_at'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid', description: 'Opcional: id generado en la app. Reintentar con el mismo id devuelve lo ya creado; un id de otra cuenta o borrado responde 409.'),
        new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 200),
        new OA\Property(property: 'notes', type: 'string', nullable: true, maxLength: 5000),
        new OA\Property(property: 'started_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'exercises', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithWorkoutExerciseInput'), description: 'Documento completo; ausentes se borran; orden determina posición y límite max_exercises_per_workout.'),
        new OA\Property(property: 'completed_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'routine_id', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'routine_name', type: 'string', nullable: true, maxLength: 200, description: 'Nombre de la rutina al iniciar; por defecto, el de routine_id.'),
        new OA\Property(property: 'client_id', type: 'string', nullable: true, maxLength: 128, pattern: '^[A-Za-z0-9_-]{1,128}$', description: 'Idempotencia: si ya hay una sesión de la cuenta con este valor, se devuelve con 200 sin crear otra.'),
        new OA\Property(
            property: 'replaces',
            type: 'array',
            maxItems: 10,
            items: new OA\Items(oneOf: [
                new OA\Schema(type: 'string', format: 'uuid'),
                new OA\Schema(
                    type: 'object',
                    required: ['id', 'version'],
                    properties: [
                        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                        new OA\Property(property: 'version', type: 'integer', minimum: 1),
                    ],
                ),
            ]),
            description: 'Entrenamientos que este sustituye (fusión hecha en la aplicación): UUID o {id, version}. Se comprueban bajo bloqueo antes de escribir y se borran en la misma transacción. Si alguno no existe (404), está en curso o cambió de versión (409), no se guarda nada.',
        ),
    ],
    description: 'Inicio y fin pasados; duración máxima max_workout_hours. No consume la sesión en curso.',
)]
class WorkoutLogSchema {}
