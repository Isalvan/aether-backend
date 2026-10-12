<?php

use Illuminate\Support\Facades\Route;
use Platform\Identity\Http\Controllers\AccountIdentityController;

Route::get('/identities', [AccountIdentityController::class, 'index']);
Route::delete('/identities/google', [AccountIdentityController::class, 'destroy'])->middleware('throttle:sensitive');
