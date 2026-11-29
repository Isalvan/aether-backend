<?php

use Flowt\Subscriptions\Http\Controllers\SubscriptionController;
use Illuminate\Support\Facades\Route;

Route::get('/subscriptions', [SubscriptionController::class, 'index']);
Route::post('/subscriptions', [SubscriptionController::class, 'store']);
Route::get('/subscriptions/upcoming', [SubscriptionController::class, 'upcoming']);
Route::get('/subscriptions/{subscription}', [SubscriptionController::class, 'show'])->whereUuid('subscription');
Route::patch('/subscriptions/{subscription}', [SubscriptionController::class, 'update'])->whereUuid('subscription');
Route::delete('/subscriptions/{subscription}', [SubscriptionController::class, 'destroy'])->whereUuid('subscription');
Route::post('/subscriptions/{subscription}/cancel', [SubscriptionController::class, 'cancel'])->whereUuid('subscription');

// Suscripciones de Flowt.
