<?php

use Illuminate\Support\Facades\Route;
use Zenith\BodyWeight\Http\Controllers\BodyWeightController;

Route::get('body-weight', [BodyWeightController::class, 'index']);
Route::get('body-weight/summary', [BodyWeightController::class, 'summary']);
Route::put('body-weight/{date}', [BodyWeightController::class, 'put']);
Route::delete('body-weight/{date}', [BodyWeightController::class, 'destroy']);
