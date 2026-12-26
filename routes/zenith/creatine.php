<?php

use Illuminate\Support\Facades\Route;
use Zenith\Creatine\Http\Controllers\CreatineController;

Route::get('creatine', [CreatineController::class, 'index']);
Route::put('creatine/{date}', [CreatineController::class, 'put']);
Route::delete('creatine/{date}', [CreatineController::class, 'destroy']);
