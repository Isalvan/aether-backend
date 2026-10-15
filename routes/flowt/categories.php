<?php

use Flowt\Categories\Http\Controllers\CategoryController;
use Illuminate\Support\Facades\Route;

Route::get('/categories', [CategoryController::class, 'index']);
Route::post('/categories', [CategoryController::class, 'store']);
Route::patch('/categories/{category}', [CategoryController::class, 'update'])->whereUuid('category');
Route::delete('/categories/{category}', [CategoryController::class, 'destroy'])->whereUuid('category');
