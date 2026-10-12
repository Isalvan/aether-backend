<?php

// Contraseña y sesiones de la cuenta propia: se carga desde routes/api.php dentro del grupo /api/v1/account,
// ya protegido con sesión válida.

use Illuminate\Support\Facades\Route;
use Platform\Identity\Http\Controllers\AccountPasswordController;

Route::put('/password', [AccountPasswordController::class, 'update'])->middleware('throttle:sensitive');
Route::post('/sessions/revoke-others', [AccountPasswordController::class, 'revokeOthers'])->middleware('throttle:sensitive');
