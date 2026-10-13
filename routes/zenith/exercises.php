<?php

use Illuminate\Support\Facades\Route;
use Zenith\Exercises\Http\Controllers\ExerciseController;

Route::get('exercises', [ExerciseController::class, 'index']);
Route::post('exercises', [ExerciseController::class, 'store']);
Route::get('exercises/{exercise}', [ExerciseController::class, 'show']);
Route::patch('exercises/{exercise}', [ExerciseController::class, 'update']);
Route::delete('exercises/{exercise}', [ExerciseController::class, 'destroy']);
