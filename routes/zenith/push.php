<?php

use Illuminate\Support\Facades\Route;
use Zenith\Push\Http\Controllers\PushController;

Route::get('push/config', [PushController::class, 'config']);
Route::put('push/subscriptions', [PushController::class, 'subscribe']);
Route::delete('push/subscriptions', [PushController::class, 'unsubscribe']);
Route::post('push/test', [PushController::class, 'test']);
Route::put('push/rest', [PushController::class, 'scheduleRest']);
Route::delete('push/rest', [PushController::class, 'cancelRest']);
