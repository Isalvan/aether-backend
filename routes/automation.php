<?php

use Automation\Penalties\Http\Controllers\PenaltyController;
use Automation\Penalties\Http\Controllers\PenaltyRuleController;
use Illuminate\Support\Facades\Route;

Route::get('/penalty-rule', [PenaltyRuleController::class, 'show']);
Route::put('/penalty-rule', [PenaltyRuleController::class, 'update']);
Route::get('/penalties', [PenaltyController::class, 'index']);
