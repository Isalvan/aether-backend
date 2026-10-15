<?php

use Flowt\Banks\Http\Controllers\BankController;
use Illuminate\Support\Facades\Route;

Route::get('/banks', [BankController::class, 'index']);
Route::post('/banks', [BankController::class, 'store']);
Route::patch('/banks/{bank}', [BankController::class, 'update'])->whereUuid('bank');
Route::delete('/banks/{bank}', [BankController::class, 'destroy'])->whereUuid('bank');
Route::put('/banks/{bank}/anchor', [BankController::class, 'anchor'])->whereUuid('bank');
