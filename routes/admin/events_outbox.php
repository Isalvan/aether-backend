<?php

use Illuminate\Support\Facades\Route;
use Platform\Events\Http\Controllers\Admin\OutboxController;

// Bandeja de salida de eventos y evento de prueba.
Route::get('/events/outbox', [OutboxController::class, 'index']);
Route::post('/events/test', [OutboxController::class, 'store']);
