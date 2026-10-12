<?php

use Illuminate\Support\Facades\Route;
use Platform\Audit\Http\Controllers\Admin\AuditEntryController;

Route::get('/audit', [AuditEntryController::class, 'index']);
Route::get('/audit/{entry}', [AuditEntryController::class, 'show']);
