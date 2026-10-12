<?php

// Rutas de administración: se cargan desde routes/api.php dentro del grupo /api/v1/admin,
// ya protegido con sesión válida y el permiso platform.admin.

use Illuminate\Support\Facades\Route;
use Platform\Identity\Http\Controllers\Admin\PasswordResetController;

Route::post('/users/{user}/password-reset', [PasswordResetController::class, 'store'])->whereUuid('user')->withTrashed();
