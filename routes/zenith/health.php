<?php

use Illuminate\Support\Facades\Route;
use Zenith\Health\Http\Controllers\HealthController;
use Zenith\Health\Http\Controllers\HealthSeriesController;

Route::get('health/days', [HealthController::class, 'index']);
Route::put('health/days', [HealthController::class, 'put']);
Route::delete('health/days/{date}', [HealthController::class, 'destroy']);
Route::put('health/minutes', [HealthSeriesController::class, 'putMinutes']);
Route::get('health/minutes', [HealthSeriesController::class, 'minutes']);
Route::put('health/sleep-stages', [HealthSeriesController::class, 'putStages']);
Route::get('health/sleep-stages', [HealthSeriesController::class, 'stages']);
Route::get('health/workouts', [HealthSeriesController::class, 'workouts']);
