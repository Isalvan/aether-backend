<?php

use Illuminate\Support\Facades\Route;
use Zenith\Settings\Http\Controllers\SettingsController;

Route::get('settings', [SettingsController::class, 'show']);
Route::put('settings', [SettingsController::class, 'update']);
