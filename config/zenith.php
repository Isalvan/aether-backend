<?php

return [
    // Clave de Zenith en el catálogo de aplicaciones de Platform (middleware app.access).
    'application_key' => 'zenith',

    // Límites por cuenta, para acotar listados sin paginar.
    'max_custom_exercises' => 500,
    'max_routines' => 200,
    'max_slots_per_routine' => 50,
    'max_options_per_slot' => 5,
    'max_sets_per_slot' => 30,
    'max_drops_per_set' => 14,
];
