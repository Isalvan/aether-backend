<?php

use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Platform\Applications\Http\Controllers\AccountAccessController;
use Platform\Applications\Http\Controllers\ApplicationImageController;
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
        require __DIR__.'/admin/password_resets.php';
        require __DIR__.'/admin/events_outbox.php';
        require __DIR__.'/admin/events_failed.php';
    });

// Imágenes públicas del catálogo de aplicaciones (sin sesión ni cookies).
Route::get('v1/applications/{key}/images/{kind}', [ApplicationImageController::class, 'show'])
    ->withoutMiddleware([EnsureFrontendRequestsAreStateful::class])
    ->middleware('throttle:public-media')
    ->where('key', '[a-z][a-z0-9-]{1,31}')
    ->whereIn('kind', ['icon', 'background']);

// Consulta de las aplicaciones con servidor propio (Percha, Radar): sin sesión ni cookies, responde solo sí o no.
Route::get('v1/applications/{key}/access/{userId}', AccountAccessController::class)
    ->withoutMiddleware([EnsureFrontendRequestsAreStateful::class])
    ->middleware('throttle:6000,1')
    ->where('key', '[a-z][a-z0-9-]{1,31}')
    ->whereUuid('userId');

// Aplicaciones del usuario autenticado.
Route::prefix('v1/applications')
    ->middleware(['web', 'account.session', 'auth:sanctum', 'throttle:session'])
    ->group(function () {
        require __DIR__.'/applications.php';
    });

// Cuenta propia: contraseña, sesiones e identidades externas.
Route::prefix('v1/account')
    ->middleware(['web', 'account.session', 'auth:sanctum', 'throttle:session'])
    ->group(function () {
        require __DIR__.'/account/password.php';
        require __DIR__.'/account/identities.php';
        require __DIR__.'/account/profile.php';
        require __DIR__.'/account/mcp-tokens.php';
        require __DIR__.'/account/mcp-oauth.php';
        require __DIR__.'/account/push-devices.php';
    });

// Bandeja de notificaciones internas del usuario autenticado.
Route::prefix('v1/notifications')
    ->middleware(['web', 'account.session', 'auth:sanctum', 'throttle:session'])
    ->group(function () {
        require __DIR__.'/notifications.php';
    });

// Automatizaciones configurables de la cuenta autenticada.
Route::prefix('v1/automation')
    ->middleware(['web', 'account.session', 'auth:sanctum', 'throttle:session'])
    ->group(function () {
        require __DIR__.'/automation.php';
    });

// Flowt: exige además tener la aplicación disponible y activada. Ser administrador no da acceso.
Route::prefix('v1/flowt')
    ->middleware(['web', 'account.session', 'auth:sanctum', 'app.access:flowt', 'throttle:session'])
    ->group(function () {
        require __DIR__.'/flowt/wallets.php';
        require __DIR__.'/flowt/categories.php';
        require __DIR__.'/flowt/transactions.php';
        require __DIR__.'/flowt/subscriptions.php';
        require __DIR__.'/flowt/settings.php';
        require __DIR__.'/flowt/banks.php';
        require __DIR__.'/flowt/mail.php';
        require __DIR__.'/flowt/receipts.php';
        require __DIR__.'/flowt/reviews.php';
        require __DIR__.'/flowt/overview.php';
        require __DIR__.'/flowt/imports.php';
    });

// Zenith: exige además tener la aplicación disponible y activada. Ser administrador no da acceso.
Route::prefix('v1/zenith')
    ->middleware(['web', 'account.session', 'auth:sanctum', 'app.access:zenith', 'throttle:session', 'zenith.changes'])
    ->group(function () {
        require __DIR__.'/zenith/settings.php';
        require __DIR__.'/zenith/exercises.php';
        require __DIR__.'/zenith/routines.php';
        require __DIR__.'/zenith/body-weight.php';
        require __DIR__.'/zenith/health.php';
        require __DIR__.'/zenith/creatine.php';
        require __DIR__.'/zenith/workouts.php';
        require __DIR__.'/zenith/stats.php';
        require __DIR__.'/zenith/plan.php';
        require __DIR__.'/zenith/streak.php';
        require __DIR__.'/zenith/compliance.php';
        require __DIR__.'/zenith/achievements.php';
        require __DIR__.'/zenith/push.php';
        require __DIR__.'/zenith/hub-card.php';
    });

// Flujos de acceso sin sesión previa.
Route::prefix('v1/auth/google')->middleware(['web', 'throttle:auth'])->group(function () {
    require __DIR__.'/auth/google.php';
});

Route::prefix('v1/auth/password')->middleware(['web', 'throttle:auth'])->group(function () {
    require __DIR__.'/auth/password.php';
});
