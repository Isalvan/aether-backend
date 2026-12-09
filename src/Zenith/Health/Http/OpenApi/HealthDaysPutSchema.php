<?php

namespace Zenith\Health\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithHealthDaysPut', type: 'object', required: ['days'],
    description: 'Hasta 400 días. Se fusiona con lo guardado: un campo que no viene se conserva y uno a null se borra. Mismos nombres que ZenithHealthDay (sin id, source ni marcas de tiempo).',
    properties: [
        new OA\Property(property: 'days', type: 'array', minItems: 1, maxItems: 400, items: new OA\Items(type: 'object', required: ['date'], properties: [
            new OA\Property(property: 'date', type: 'string', format: 'date', description: 'Hasta mañana en la zona de la cuenta.'),
            new OA\Property(property: 'steps', type: 'integer', minimum: 0, maximum: 200000, nullable: true),
            new OA\Property(property: 'distance_km', type: 'number', minimum: 0, maximum: 500, nullable: true),
            new OA\Property(property: 'active_kcal', type: 'integer', minimum: 0, maximum: 20000, nullable: true),
            new OA\Property(property: 'heart_rate', type: 'object', nullable: true, description: 'avg, min y max en lpm (20 a 250).'),
            new OA\Property(property: 'resting_heart_rate', type: 'integer', minimum: 20, maximum: 200, nullable: true),
            new OA\Property(property: 'hrv_ms', type: 'integer', minimum: 1, maximum: 500, nullable: true),
            new OA\Property(property: 'spo2', type: 'object', nullable: true, description: 'avg y min en % (50 a 100, un decimal).'),
            new OA\Property(property: 'respiratory_rate', type: 'number', minimum: 3, maximum: 80, nullable: true),
            new OA\Property(property: 'vo2max', type: 'number', minimum: 5, maximum: 100, nullable: true),
            new OA\Property(property: 'sleep', type: 'object', nullable: true, description: 'Minutos (0 a 1440; en cama hasta 2880) e instantes ISO 8601 con zona.'),
        ])),
    ],
)]
class HealthDaysPutSchema {}
