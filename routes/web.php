<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

if (config('platform.console.enabled') && app()->environment('local', 'testing')) {
    Route::get('/console', function () {
        $path = resource_path('console/index.html');
        abort_unless(file_exists($path), 404);

        return response()->file($path, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    });

    Route::get('/console/{file}', function (string $file) {
        $mimeTypes = [
            'app.js' => 'text/javascript; charset=UTF-8',
            'app.css' => 'text/css; charset=UTF-8',
        ];

        abort_unless(isset($mimeTypes[$file]), 404);

        $path = resource_path('console/'.$file);
        abort_unless(file_exists($path), 404);

        return response()->file($path, [
            'Content-Type' => $mimeTypes[$file],
            'Cache-Control' => 'no-store',
        ]);
    })->whereIn('file', ['app.js', 'app.css']);
}
