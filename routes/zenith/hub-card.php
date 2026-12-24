<?php

use Illuminate\Support\Facades\Route;
use Zenith\HubCard\Http\Controllers\HubCardController;

Route::get('/hub-card', [HubCardController::class, 'show'])->name('hub-card.zenith');
