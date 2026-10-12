<?php

return [
    'auth' => [
        // Adónde vuelve el navegador al terminar el flujo de Google (ruta del mismo origen o URL del frontend).
        'google_return_url' => env('AETHER_GOOGLE_RETURN_URL', '/console'),
        // Minutos de validez de un restablecimiento de contraseña emitido por un administrador.
        'password_reset_ttl_minutes' => (int) env('AETHER_PASSWORD_RESET_TTL_MINUTES', 60),
    ],
    'console' => [
        'enabled' => (bool) env('AETHER_DEV_CONSOLE', false),
    ],
    'invitations' => [
        'ttl_days' => (int) env('AETHER_INVITATION_TTL_DAYS', 7),
    ],
];
