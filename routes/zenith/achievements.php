<?php

use Illuminate\Support\Facades\Route;
use Zenith\Achievements\Http\Controllers\AchievementController;

Route::get('achievements', [AchievementController::class, 'index']);
Route::post('achievements/sync', [AchievementController::class, 'sync']);
Route::get('achievements/seen', [AchievementController::class, 'seen']);
Route::put('achievements/seen', [AchievementController::class, 'saveSeen']);
