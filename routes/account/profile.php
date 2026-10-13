<?php

// Perfil y preferencias de la cuenta autenticada.
use Illuminate\Support\Facades\Route;
use Platform\Accounts\Http\Controllers\AccountPreferencesController;
use Platform\Accounts\Http\Controllers\AccountProfileController;

Route::get('/profile', [AccountProfileController::class, 'show']);
Route::patch('/profile', [AccountProfileController::class, 'update']);
Route::get('/preferences', [AccountPreferencesController::class, 'show']);
Route::put('/preferences', [AccountPreferencesController::class, 'update']);
