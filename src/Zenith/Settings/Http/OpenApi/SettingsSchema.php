<?php

namespace Zenith\Settings\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ZenithSettings', type: 'object',
    description: 'Actualización parcial. Solo los campos opcionales de perfil, días y hora admiten null. Los campos desconocidos se ignoran. El objetivo semanal se obtiene del plan activo.',
    properties: [
        new OA\Property(property: 'weight_unit', type: 'string', enum: ['kg', 'lb'], default: 'kg', description: 'Preferencia de presentación; los pesos siempre son kg'),
        new OA\Property(property: 'distance_unit', type: 'string', enum: ['km', 'mi'], default: 'km'),
        new OA\Property(property: 'available_days', type: 'array', nullable: true, uniqueItems: true, items: new OA\Items(type: 'integer', minimum: 0, maximum: 6), description: '0 domingo; respuesta ordenada'),
        new OA\Property(property: 'height_cm', type: 'number', nullable: true, minimum: 0, exclusiveMinimum: true, maximum: 300),
        new OA\Property(property: 'birth_date', type: 'string', format: 'date', nullable: true, description: 'Anterior a hoy local y desde 1900-01-01'),
        new OA\Property(property: 'target_weight_kg', type: 'number', nullable: true, minimum: 0, exclusiveMinimum: true, maximum: 1000),
        new OA\Property(property: 'goal', type: 'string', nullable: true, maxLength: 200),
        new OA\Property(property: 'injuries', type: 'string', nullable: true, maxLength: 2000),
        new OA\Property(property: 'description', type: 'string', nullable: true, maxLength: 2000),
        new OA\Property(property: 'effort_scale', type: 'string', enum: ['rpe', 'rir'], default: 'rpe'),
        new OA\Property(property: 'internal_reminders_enabled', type: 'boolean', default: false),
        new OA\Property(property: 'reminder_time', type: 'string', nullable: true, pattern: '^(?:[01][0-9]|2[0-3]):[0-5][0-9]$'),
        new OA\Property(property: 'creatine_enabled', type: 'boolean', default: false, description: 'Recordatorio de creatina en la app Android'),
        new OA\Property(property: 'creatine_time', type: 'string', nullable: true, example: '10:00'),
        new OA\Property(property: 'creatine_last_time', type: 'string', nullable: true, example: '23:00', description: 'Segundo aviso si el día se acaba sin marcarla'),
        new OA\Property(property: 'creatine_periods', type: 'array', nullable: true, items: new OA\Items(type: 'object'), description: 'Periodos {from, to} con el recordatorio activado'),
        new OA\Property(property: 'rest_push_enabled', type: 'boolean', default: false, description: 'Aviso push al terminar el descanso durante un entreno'),
        new OA\Property(property: 'theme', type: 'string', nullable: true, enum: ['zenith', 'obsidiana', 'forja', 'monocromo', 'neon', 'void_gold'], description: 'Tema visual elegido entre las recompensas del árbol de logros'),
        new OA\Property(property: 'title', type: 'string', nullable: true, maxLength: 60, description: 'Título del árbol de logros que se muestra en el perfil'),
        new OA\Property(property: 'reminder_days', type: 'array', nullable: true, uniqueItems: true, items: new OA\Items(type: 'integer', minimum: 0, maximum: 6)),
        new OA\Property(property: 'favorite_exercises', type: 'array', nullable: true, maxItems: 500, uniqueItems: true, items: new OA\Items(type: 'string', maxLength: 100), description: 'Favoritos de la biblioteca: clave del sistema o UUID del ejercicio propio'),
        new OA\Property(property: 'report_configs', type: 'array', nullable: true, maxItems: 50, items: new OA\Items(type: 'object'), description: 'Configuraciones guardadas del constructor de informes (formato de la app, hasta 200 KB)'),
    ],
)]
class SettingsSchema {}
