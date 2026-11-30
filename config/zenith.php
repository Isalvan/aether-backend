<?php

return [
    // Clave de Zenith en el catálogo de aplicaciones de Platform (middleware app.access).
    'application_key' => 'zenith',

    // Límites por cuenta, para acotar listados sin paginar.
    'max_custom_exercises' => 500,
    'max_routines' => 200,
    'max_slots_per_routine' => 50,
    'max_options_per_slot' => 11,
    'max_sets_per_slot' => 30,
    'max_drops_per_set' => 14,

    // Entrenamientos.
    'max_exercises_per_workout' => 50,
    'max_sets_per_exercise' => 30,
    // Duración máxima de una sesión y antigüedad máxima de la hora de inicio de una sesión en curso.
    'max_workout_hours' => 12,

    // Actividades de cardio admitidas (código => etiqueta), las de la aplicación original.
    'cardio_activities' => [
        'treadmill' => 'Cinta',
        'running' => 'Correr',
        'cycling' => 'Ciclismo',
        'stationary_bike' => 'Bici estática',
        'rowing' => 'Remo',
        'elliptical' => 'Elíptica',
        'walking' => 'Caminar',
        'other' => 'Otro',
    ],

    // Notificaciones push (Web Push con VAPID). Deben ser las mismas claves que usaba el Worker original para que
    // sigan valiendo las suscripciones de los dispositivos. Sin claves, el push queda desactivado.
    'push' => [
        'vapid_public_key' => env('ZENITH_VAPID_PUBLIC_KEY'),
        'vapid_private_key' => env('ZENITH_VAPID_PRIVATE_KEY'),
        'vapid_subject' => env('ZENITH_VAPID_SUBJECT'),
    ],

    // Planificación.
    'max_schedule_weeks' => 12,
    'max_schedule_templates' => 50,

    // Logros por niveles (los de la aplicación original). `metric` indica de qué cifra derivada dependen.
    'achievements' => [
        'iron_baptism' => ['name' => 'Legión Zenith', 'metric' => 'sessions_total', 'tiers' => [1, 10, 50, 100, 500]],
        'ton_club' => ['name' => 'Leviatán del Volumen', 'metric' => 'max_session_volume_kg', 'tiers' => [2500, 5000, 10000, 20000]],
        'pr_slayer' => ['name' => 'Rompe-Límites', 'metric' => 'personal_bests_beaten', 'tiers' => [1, 10, 50, 100, 250]],
        'weekly_fire' => ['name' => 'Fuego Semanal', 'metric' => 'weekly_streak_best', 'tiers' => [4, 12, 24, 52]],
        'heavy_titan' => ['name' => 'Titán del Hierro', 'metric' => 'max_weight_lifted_kg', 'tiers' => [40, 80, 120, 160, 200]],
        'iron_forge' => ['name' => 'Forja de Hierro', 'metric' => 'completed_sets_total', 'tiers' => [100, 500, 1000, 2500, 5000]],
    ],
];
