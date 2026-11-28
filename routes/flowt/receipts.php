<?php

use Flowt\Receipts\Http\Controllers\ReceiptController;
use Flowt\Receipts\Http\Controllers\ReceiptScanController;
use Illuminate\Support\Facades\Route;

Route::post('/receipts/scan', ReceiptScanController::class);
Route::post('/receipts/split', [ReceiptController::class, 'split']);
Route::get('/transactions/{transaction}/receipt', [ReceiptController::class, 'show'])->whereUuid('transaction');
Route::get('/transactions/{transaction}/receipt/payments', [ReceiptController::class, 'payments'])->whereUuid('transaction');
Route::put('/transactions/{transaction}/receipt', [ReceiptController::class, 'update'])->whereUuid('transaction');
Route::delete('/transactions/{transaction}/receipt', [ReceiptController::class, 'destroy'])->whereUuid('transaction');
