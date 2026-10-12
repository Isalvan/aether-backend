<?php

use Illuminate\Support\Facades\Route;
use Platform\Notifications\Http\Controllers\NotificationController;

// Notificaciones del usuario.
Route::get('/', [NotificationController::class, 'index']);
Route::get('/unread-count', [NotificationController::class, 'unreadCount']);
Route::post('/read-all', [NotificationController::class, 'readAll']);
Route::post('/{notification}/read', [NotificationController::class, 'read'])->whereUuid('notification');
Route::delete('/{notification}', [NotificationController::class, 'destroy'])->whereUuid('notification');
