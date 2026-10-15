<?php

use Illuminate\Support\Facades\Route;
use Zenith\Compliance\Http\Controllers\ComplianceController;

Route::get('compliance/weeks', [ComplianceController::class, 'index']);
