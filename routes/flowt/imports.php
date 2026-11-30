<?php

use Flowt\Imports\Http\Controllers\ImportedIdController;
use Illuminate\Support\Facades\Route;

Route::post('/imported-ids', ImportedIdController::class);
