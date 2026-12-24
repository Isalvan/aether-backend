<?php

use Flowt\Overview\Http\Controllers\HubCardController;
use Flowt\Overview\Http\Controllers\OverviewController;
use Illuminate\Support\Facades\Route;

Route::get('/overview', [OverviewController::class, 'show']);
Route::get('/hub-card', [HubCardController::class, 'show'])->name('hub-card.flowt');
