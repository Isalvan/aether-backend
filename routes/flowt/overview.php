<?php

use Flowt\Overview\Http\Controllers\OverviewController;
use Illuminate\Support\Facades\Route;

Route::get('/overview', [OverviewController::class, 'show']);
