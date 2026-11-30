<?php

namespace Zenith\Achievements\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'ZenithAchievement', type: 'object', required: ['code', 'name', 'family', 'icon', 'description', 'secret', 'composite', 'thresholds', 'level', 'max_level', 'value', 'level_dates', 'next_threshold', 'current', 'target', 'ratio', 'unlocked'], properties: [
    new OA\Property(property: 'code', type: 'string', example: 'disciplina_de_acero'),
    new OA\Property(property: 'name', type: 'string'),
    new OA\Property(property: 'family', type: 'string', enum: ['constancia', 'fuerza', 'volumen', 'cardio', 'records', 'curiosos']),
    new OA\Property(property: 'icon', type: 'string', description: 'Nombre del icono de lucide-react'),
    new OA\Property(property: 'description', type: 'string'),
    new OA\Property(property: 'secret', type: 'boolean', description: 'La aplicación no lo enseña hasta conseguirlo'),
    new OA\Property(property: 'composite', type: 'boolean', description: 'Puntúa de 1 a 4 con varias vías; los niveles se describen en level_labels'),
    new OA\Property(property: 'thresholds', type: 'array', items: new OA\Items(type: 'number'), description: 'Umbral de cada nivel en la unidad base'),
    new OA\Property(property: 'unit', type: 'string', nullable: true),
    new OA\Property(property: 'divisor', type: 'number', nullable: true, description: 'Solo para mostrar (kg → t)'),
    new OA\Property(property: 'level_labels', type: 'array', nullable: true, items: new OA\Items(type: 'string')),
    new OA\Property(property: 'level', type: 'integer', minimum: 0, maximum: 4),
    new OA\Property(property: 'max_level', type: 'integer'),
    new OA\Property(property: 'value', type: 'number'),
    new OA\Property(property: 'level_dates', type: 'array', items: new OA\Items(type: 'string', format: 'date', nullable: true), description: 'Día (Europe/Madrid) en que se alcanzó cada nivel'),
    new OA\Property(property: 'next_threshold', type: 'number', nullable: true),
    new OA\Property(property: 'current', type: 'number'),
    new OA\Property(property: 'target', type: 'number', nullable: true),
    new OA\Property(property: 'progress_unit', type: 'string', nullable: true),
    new OA\Property(property: 'progress_label', type: 'string', nullable: true),
    new OA\Property(property: 'ratio', type: 'number', minimum: 0, maximum: 1),
    new OA\Property(property: 'unlocked', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithAchievementGranted')),
])]
#[OA\Schema(schema: 'ZenithAchievementsMeta', type: 'object', required: ['summary', 'tree', 'levels', 'families'], properties: [
    new OA\Property(property: 'summary', type: 'object', properties: [
        new OA\Property(property: 'unlocked', type: 'integer'), new OA\Property(property: 'total', type: 'integer'),
        new OA\Property(property: 'levels', type: 'integer'), new OA\Property(property: 'max_levels', type: 'integer'),
    ]),
    new OA\Property(property: 'tree', type: 'object', description: 'Árbol de habilidades; las recompensas son solo texto', properties: [
        new OA\Property(property: 'unlocked', type: 'integer'), new OA\Property(property: 'total', type: 'integer'),
        new OA\Property(property: 'branches', type: 'array', items: new OA\Items(type: 'object')),
        new OA\Property(property: 'nodes', type: 'array', items: new OA\Items(type: 'object', properties: [
            new OA\Property(property: 'id', type: 'string'), new OA\Property(property: 'branch', type: 'string'), new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'reward', type: 'object'), new OA\Property(property: 'unlocked', type: 'boolean'),
            new OA\Property(property: 'requirements', type: 'array', items: new OA\Items(type: 'object', properties: [
                new OA\Property(property: 'text', type: 'string'), new OA\Property(property: 'met', type: 'boolean'),
            ])),
        ])),
    ]),
    new OA\Property(property: 'levels', type: 'array', items: new OA\Items(type: 'object')),
    new OA\Property(property: 'families', type: 'array', items: new OA\Items(type: 'object')),
    new OA\Property(property: 'newly_unlocked', type: 'array', description: 'Solo en la sincronización', items: new OA\Items(ref: '#/components/schemas/ZenithAchievementUnlock')),
])]
class AchievementSchema {}
