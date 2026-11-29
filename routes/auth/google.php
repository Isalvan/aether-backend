<?php

use Illuminate\Support\Facades\Route;
use Platform\Identity\Http\Controllers\GoogleAuthController;
use Platform\Identity\Http\Controllers\GoogleIdTokenController;

Route::post('/invitation', [GoogleAuthController::class, 'invitation']);
Route::get('/redirect', [GoogleAuthController::class, 'redirect']);
Route::get('/callback', [GoogleAuthController::class, 'callback']);
Route::post('/id-token', GoogleIdTokenController::class);
