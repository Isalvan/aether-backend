<?php

use Illuminate\Support\Facades\Route;
use Zenith\Streak\Http\Controllers\StreakController;

Route::get('streak', [StreakController::class, 'show']);
Route::get('streak-protections', [StreakController::class, 'index']);
Route::put('streak-protections/{date}', [StreakController::class, 'put']);
Route::delete('streak-protections/{date}', [StreakController::class, 'destroy']);
