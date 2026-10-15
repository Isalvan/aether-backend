<?php

// Ajustes y PIN de Flowt.
use Flowt\Settings\Http\Controllers\SettingsController;
use Illuminate\Support\Facades\Route;

Route::get('/settings', [SettingsController::class, 'show']);
Route::put('/settings', [SettingsController::class, 'update']);
Route::put('/settings/pin', [SettingsController::class, 'setPin'])->middleware('throttle:sensitive');
Route::delete('/settings/pin', [SettingsController::class, 'removePin'])->middleware('throttle:sensitive');
Route::post('/settings/pin/verify', [SettingsController::class, 'verifyPin'])->middleware('throttle:sensitive');
