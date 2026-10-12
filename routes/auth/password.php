<?php

// Restablecimiento de contraseña sin sesión: se carga desde routes/api.php dentro del grupo /api/v1/auth/password
// (middleware web y throttle:auth).

use Illuminate\Support\Facades\Route;
use Platform\Identity\Http\Controllers\PasswordResetController;

Route::post('/reset', [PasswordResetController::class, 'store']);
