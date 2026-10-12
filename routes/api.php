<?php

use Illuminate\Support\Facades\Route;
use Platform\Identity\Http\Controllers\AuthController;

Route::prefix('v1/auth')->middleware(['web', 'throttle:auth'])->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);
});

Route::prefix('v1/auth')->middleware(['web', 'account.session', 'auth:sanctum', 'throttle:session'])->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);
});

// Administración: exige sesión válida y rol global admin. Cada recurso vive en su fichero.
Route::prefix('v1/admin')
    ->middleware(['web', 'account.session', 'auth:sanctum', 'can:platform.admin', 'throttle:session'])
    ->group(function () {
        require __DIR__.'/admin/users.php';
        require __DIR__.'/admin/invitations.php';
        require __DIR__.'/admin/audit.php';
        require __DIR__.'/admin/applications.php';
    });

// Aplicaciones del usuario autenticado.
Route::prefix('v1/applications')
    ->middleware(['web', 'account.session', 'auth:sanctum', 'throttle:session'])
    ->group(function () {
        require __DIR__.'/applications.php';
    });
