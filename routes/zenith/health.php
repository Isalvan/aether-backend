<?php

use Illuminate\Support\Facades\Route;
use Zenith\Health\Http\Controllers\HealthController;

Route::get('health/days', [HealthController::class, 'index']);
Route::put('health/days', [HealthController::class, 'put']);
Route::delete('health/days/{date}', [HealthController::class, 'destroy']);
