<?php

// Rutas de administración: se cargan desde routes/api.php dentro del grupo /api/v1/admin,
// ya protegido con sesión válida y el permiso platform.admin.

use Illuminate\Support\Facades\Route;
use Platform\Identity\Http\Controllers\Admin\UserController;

Route::get('/users', [UserController::class, 'index']);
Route::post('/users', [UserController::class, 'store']);
Route::get('/users/{user}', [UserController::class, 'show'])->whereUuid('user')->withTrashed();
Route::patch('/users/{user}/status', [UserController::class, 'status'])->whereUuid('user')->withTrashed();
Route::patch('/users/{user}/role', [UserController::class, 'role'])->whereUuid('user')->withTrashed();
Route::delete('/users/{user}', [UserController::class, 'destroy'])->whereUuid('user')->withTrashed();
Route::post('/users/{user}/restore', [UserController::class, 'restore'])->whereUuid('user')->withTrashed();
