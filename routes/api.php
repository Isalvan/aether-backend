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
