<?php

use Illuminate\Support\Facades\Route;
use Platform\Notifications\Http\Controllers\PushDeviceController;

Route::put('/push-devices', [PushDeviceController::class, 'store']);
Route::delete('/push-devices', [PushDeviceController::class, 'destroy']);
