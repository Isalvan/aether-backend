<?php

use Illuminate\Support\Facades\Route;
use Zenith\Stats\Http\Controllers\StatsController;

Route::get('exercises/{exercise}/history', [StatsController::class, 'history']);
Route::get('exercises/{exercise}/last', [StatsController::class, 'last']);
Route::get('personal-bests', [StatsController::class, 'personalBests']);
Route::post('personal-bests/rebuild', [StatsController::class, 'rebuild'])->middleware('throttle:sensitive');
Route::get('stats/summary', [StatsController::class, 'summary']);

// Rutas de Zenith: historial por ejercicio, marcas personales y estadísticas.
