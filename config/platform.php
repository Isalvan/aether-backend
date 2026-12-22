<?php

use Automation\Penalties\Consumers\FlowtPenaltyResultsConsumer;
use Automation\Penalties\Consumers\ZenithComplianceConsumer;
use Flowt\Penalties\Consumers\PenaltiesConsumer;
use Platform\Events\Consumers\DiagnosticsConsumer;
use Platform\Notifications\Consumers\NotificationsConsumer;

return [
    'accounts' => [
        // Idiomas que una cuenta puede elegir en sus preferencias.
        'locales' => ['es-ES', 'en-US'],
    ],
    'auth' => [
        // Adónde vuelve el navegador al terminar el flujo de Google (ruta del mismo origen o URL del frontend).
        'google_return_url' => env('AETHER_GOOGLE_RETURN_URL', '/console'),
        // Otros destinos que un frontend puede pedir con `return` (URLs exactas separadas por comas). La frontend_url de
        // cada aplicación del catálogo ya vale sin añadirla aquí (Platform\Applications\CatalogFrontends).
        'google_return_urls' => explode(',', (string) env('AETHER_GOOGLE_RETURN_URLS', '')),
        // Minutos de validez de un restablecimiento de contraseña emitido por un administrador.
        'password_reset_ttl_minutes' => (int) env('AETHER_PASSWORD_RESET_TTL_MINUTES', 60),
    ],
    'mcp' => [
        // Pantalla de consentimiento OAuth de cada aplicación; /oauth/authorize lleva allí con la misma petición.
        'consent_urls' => [
            'flowt' => env('AETHER_MCP_FLOWT_CONSENT_URL'),
            'zenith' => env('AETHER_MCP_ZENITH_CONSENT_URL'),
        ],
    ],
    'console' => [
        'enabled' => (bool) env('AETHER_DEV_CONSOLE', false),
    ],
    // Swagger UI y el JSON de OpenAPI (/api/documentation, /docs). En producción solo con AETHER_API_DOCS=true.
    'api_docs' => [
        'enabled' => (bool) env('AETHER_API_DOCS', env('APP_ENV', 'production') !== 'production'),
    ],
    'events' => [
        // Prefijo de exchange y colas. Las pruebas usan uno propio para no tocar las colas de desarrollo.
        'prefix' => env('AETHER_EVENTS_PREFIX', 'aether'),
        'connection' => [
            'host' => env('RABBITMQ_HOST', 'rabbitmq'),
            'port' => (int) env('RABBITMQ_PORT', 5672),
            'user' => env('RABBITMQ_USER', 'guest'),
            'password' => env('RABBITMQ_PASSWORD', 'guest'),
            'vhost' => env('RABBITMQ_VHOST', '/'),
            'timeout' => (float) env('RABBITMQ_TIMEOUT', 3),
            // Sin latido: los procesos sondean el broker con frecuencia y un corte de red aparece como error de E/S.
            'heartbeat' => (int) env('RABBITMQ_HEARTBEAT', 0),
        ],
        // Segundos de espera antes de cada reintento de consumo. Tras el último, el mensaje va a la cola de fallos.
        // Cambiar estos valores exige recrear las colas: php artisan aether:events:setup --fresh
        'retry_delays' => array_map(intval(...), explode(',', (string) env('AETHER_EVENTS_RETRY_DELAYS', '5,30,120'))),
        'outbox' => [
            'batch' => (int) env('AETHER_OUTBOX_BATCH', 50),
            'poll_milliseconds' => (int) env('AETHER_OUTBOX_POLL_MS', 1000),
            // Espera creciente entre intentos de publicación cuando el broker no responde.
            'retry_base_seconds' => 5,
            'retry_max_seconds' => 300,
        ],
        // Días que se conservan los eventos ya publicados y los registros de mensajes consumidos.
        'retention_days' => (int) env('AETHER_EVENTS_RETENTION_DAYS', 30),
        // Consumidores: nombre estable => clase que aplica el efecto y eventos a los que se suscribe.
        'consumers' => [
            'automation.compliance' => [
                'handler' => ZenithComplianceConsumer::class,
                'events' => ['zenith.compliance.shortfall_declared', 'zenith.compliance.shortfall_resolved'],
            ],
            'flowt.penalties' => [
                'handler' => PenaltiesConsumer::class,
                'events' => ['automation.penalty.requested', 'automation.penalty.refund_requested'],
            ],
            'automation.penalty_results' => [
                'handler' => FlowtPenaltyResultsConsumer::class,
                'events' => ['flowt.penalty.posted', 'flowt.penalty.voided', 'flowt.penalty.rejected'],
            ],
            'platform.notifications' => [
                'handler' => NotificationsConsumer::class,
                'events' => ['platform.user.registered', 'platform.application.access_granted'],
            ],
            'platform.diagnostics' => [
                'handler' => DiagnosticsConsumer::class,
                'events' => ['platform.system.test'],
            ],
        ],
    ],
    'invitations' => [
        'ttl_days' => (int) env('AETHER_INVITATION_TTL_DAYS', 7),
    ],
];
