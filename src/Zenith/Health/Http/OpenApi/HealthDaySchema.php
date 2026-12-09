<?php

namespace Zenith\Health\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithHealthDay', type: 'object',
    description: 'Resumen de salud de un día leído de Health Connect. Toda métrica puede ser null.',
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'date', type: 'string', format: 'date', description: 'Día local de la cuenta; la noche cuenta para el día en que te despiertas.'),
        new OA\Property(property: 'steps', type: 'integer', nullable: true),
        new OA\Property(property: 'distance_km', type: 'number', nullable: true),
        new OA\Property(property: 'active_kcal', type: 'integer', nullable: true),
        new OA\Property(property: 'heart_rate', type: 'object', properties: [
            new OA\Property(property: 'avg', type: 'integer', nullable: true),
            new OA\Property(property: 'min', type: 'integer', nullable: true),
            new OA\Property(property: 'max', type: 'integer', nullable: true),
        ]),
        new OA\Property(property: 'resting_heart_rate', type: 'integer', nullable: true),
        new OA\Property(property: 'hrv_ms', type: 'integer', nullable: true),
        new OA\Property(property: 'spo2', type: 'object', properties: [
            new OA\Property(property: 'avg', type: 'number', nullable: true),
            new OA\Property(property: 'min', type: 'number', nullable: true),
        ]),
        new OA\Property(property: 'respiratory_rate', type: 'number', nullable: true),
        new OA\Property(property: 'vo2max', type: 'number', nullable: true),
        new OA\Property(property: 'sleep', type: 'object', properties: [
            new OA\Property(property: 'minutes', type: 'integer', nullable: true),
            new OA\Property(property: 'in_bed_minutes', type: 'integer', nullable: true),
            new OA\Property(property: 'deep_minutes', type: 'integer', nullable: true),
            new OA\Property(property: 'rem_minutes', type: 'integer', nullable: true),
            new OA\Property(property: 'light_minutes', type: 'integer', nullable: true),
            new OA\Property(property: 'awake_minutes', type: 'integer', nullable: true),
            new OA\Property(property: 'start', type: 'string', format: 'date-time', nullable: true),
            new OA\Property(property: 'end', type: 'string', format: 'date-time', nullable: true),
        ]),
        new OA\Property(property: 'source', type: 'string', enum: ['health_connect', 'import']),
        new OA\Property(property: 'synced_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time'),
    ],
)]
class HealthDaySchema {}
