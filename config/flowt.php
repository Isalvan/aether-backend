<?php

return [
    // Clave de Flowt en el catálogo de aplicaciones de Platform (middleware app.access).
    'application_key' => 'flowt',

    'mail' => [
        // El mismo cliente OAuth de Google, con un callback e intención independientes del acceso.
        'redirect_uri' => env('FLOWT_GMAIL_REDIRECT_URI', rtrim((string) env('APP_URL', 'http://localhost:8000'), '/').'/api/v1/flowt/mail/gmail/callback'),
        'return_url' => env('FLOWT_GMAIL_RETURN_URL'),
        'pubsub_topic' => env('FLOWT_GMAIL_PUBSUB_TOPIC'),
        'pubsub_subscription' => env('FLOWT_GMAIL_PUBSUB_SUBSCRIPTION'),
        'pubsub_credentials' => env('FLOWT_GMAIL_PUBSUB_CREDENTIALS'),
    ],

    // Escaneo de tickets con la clave y el modelo de Gemini de cada cuenta (los de los correos
    // bancarios, elegidos en Flowt). Este modelo solo se usa si la cuenta no tiene ninguno.
    'receipts' => [
        'model' => env('FLOWT_RECEIPT_AI_MODEL', 'gemini-3.5-flash-lite'),
        'scans_per_minute' => 10,
    ],

    // Divisas admitidas en carteras y movimientos (ISO 4217). La primera es la de por defecto.
    'currencies' => ['EUR', 'USD', 'GBP'],

    // Importe máximo de un movimiento en unidades mínimas (céntimos): 10.000 millones.
    'max_amount_minor' => 1_000_000_000_000,

    // Límites por cuenta, para acotar listados sin paginar.
    'max_wallets' => 100,
    'max_custom_categories' => 200,
    'max_subscriptions' => 200,

    // Enlaces de compensación vigentes que admite un mismo movimiento.
    'max_compensations_per_transaction' => 50,
];
