<?php

use Illuminate\Support\Facades\Route;
use Platform\Applications\Http\Controllers\ApplicationController;

Route::get('/', [ApplicationController::class, 'index']);
Route::post('/{key}/activation', [ApplicationController::class, 'activate']);
Route::delete('/{key}/activation', [ApplicationController::class, 'deactivate']);
