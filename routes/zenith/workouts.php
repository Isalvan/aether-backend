<?php

use Illuminate\Support\Facades\Route;
use Zenith\Workouts\Http\Controllers\WorkoutController;

Route::get('workouts', [WorkoutController::class, 'index']);
Route::post('workouts', [WorkoutController::class, 'store']);
Route::get('workouts/current', [WorkoutController::class, 'current']);
Route::get('workouts/deleted', [WorkoutController::class, 'deleted']);
Route::post('workouts/log', [WorkoutController::class, 'log']);
Route::post('workouts/cardio', [WorkoutController::class, 'cardioStore']);
Route::post('workouts/merge', [WorkoutController::class, 'merge']);
Route::get('workouts/{workout}', [WorkoutController::class, 'show']);
Route::put('workouts/{workout}', [WorkoutController::class, 'replace']);
Route::post('workouts/{workout}/complete', [WorkoutController::class, 'complete']);
Route::post('workouts/{workout}/cancel', [WorkoutController::class, 'cancel']);
Route::put('workouts/{workout}/cardio', [WorkoutController::class, 'cardioReplace']);
Route::delete('workouts/{workout}', [WorkoutController::class, 'destroy']);

// Rutas de Zenith: entrenamientos.
