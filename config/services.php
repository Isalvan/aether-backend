<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', rtrim((string) env('APP_URL', 'http://localhost:8000'), '/').'/api/v1/auth/google/callback'),
        // Otros clientes OAuth cuyos ID tokens se aceptan en /auth/google/id-token (separados por comas), p. ej. el cliente web del proyecto de Firebase de Flowt que usa la app Android.
        'id_token_audiences' => explode(',', (string) env('GOOGLE_ID_TOKEN_AUDIENCES', '')),
    ],

    // Avisos push (FCM HTTP v1): JSON de la cuenta de servicio del proyecto de Firebase de las apps móviles. Vacío = sin avisos.
    'fcm' => [
        'credentials' => env('FCM_CREDENTIALS'),
    ],

];
