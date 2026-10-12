<?php

use Illuminate\Support\Facades\Route;
use Platform\Identity\Http\Controllers\GoogleAuthController;

Route::get('/redirect', [GoogleAuthController::class, 'redirect']);
Route::get('/callback', [GoogleAuthController::class, 'callback']);
