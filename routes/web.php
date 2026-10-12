<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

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
        'Content-Security-Policy' => "default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'",
    ]);
});
