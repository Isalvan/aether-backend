<?php

use Illuminate\Support\Facades\Route;
use Zenith\Routines\Http\Controllers\RoutineController;

Route::get('routines', [RoutineController::class, 'index']);
Route::post('routines', [RoutineController::class, 'store']);
Route::get('routines/{routine}', [RoutineController::class, 'show']);
Route::put('routines/{routine}', [RoutineController::class, 'replace']);
Route::patch('routines/{routine}', [RoutineController::class, 'archive']);
Route::post('routines/{routine}/duplicate', [RoutineController::class, 'duplicate']);
Route::delete('routines/{routine}', [RoutineController::class, 'destroy']);
