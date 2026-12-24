<?php

use Illuminate\Support\Facades\Route;
use Platform\Realtime\Http\Controllers\BroadcastAuthController;

Route::get('/', function () {
    return view('welcome');
});

// Política de privacidad pública: la exige Google para publicar la app OAuth (inicio de sesión y Gmail).
Route::view('/privacidad', 'legal.privacidad')->name('privacy');

// Autorización de canales privados de websockets con la misma sesión y el CSRF de la API (solo POST).
Route::post('/broadcasting/auth', BroadcastAuthController::class)->middleware(['account.session', 'auth:sanctum']);

Route::get('/console/realtime-config', function () {
    abort_unless(config('platform.console.enabled') && app()->environment('local', 'testing'), 404);
    abort_unless(request()->user('web') !== null, 401);

    // La clave pública identifica la app en el protocolo Pusher; el secreto nunca sale del servidor.
    return response()->json(['key' => config('broadcasting.connections.reverb.key')])
        ->header('Cache-Control', 'no-store');
})->middleware('account.session');

// Consola de pruebas: solo con la opción activada y en entorno local o de pruebas; en otro caso responde 404.
Route::get('/console/{file?}', function (string $file = 'index.html') {
    abort_unless(config('platform.console.enabled') && app()->environment('local', 'testing'), 404);

    $mimeTypes = [
        'index.html' => 'text/html; charset=UTF-8',
        'app.js' => 'text/javascript; charset=UTF-8',
        'app.css' => 'text/css; charset=UTF-8',
    ];

    // /console sirve el HTML; pedir index.html por nombre no está permitido.
    abort_unless(isset($mimeTypes[$file]) && ($file !== 'index.html' || request()->path() === 'console'), 404);

    return response()->file(resource_path('console/'.$file), [
        'Content-Type' => $mimeTypes[$file],
        'Cache-Control' => 'no-store',
        'X-Content-Type-Options' => 'nosniff',
        'Content-Security-Policy' => "default-src 'self'; script-src 'self' https://cdnjs.cloudflare.com/ajax/libs/pusher/8.4.0/pusher.min.js; connect-src 'self' ws://localhost:6001; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'",
    ]);
});
