<?php

use Flowt\Transactions\Http\Controllers\CompensationController;
use Flowt\Transactions\Http\Controllers\DismissalController;
use Flowt\Transactions\Http\Controllers\TaxReportController;
use Flowt\Transactions\Http\Controllers\TransactionController;
use Flowt\Transactions\Http\Controllers\TransactionInsightController;
use Illuminate\Support\Facades\Route;

Route::get('/transactions', [TransactionController::class, 'index']);
Route::post('/transactions', [TransactionController::class, 'store']);
Route::get('/transactions/summary', [TransactionInsightController::class, 'summary']);
Route::get('/transactions/{transaction}', [TransactionController::class, 'show'])->whereUuid('transaction');
Route::get('/transactions/{transaction}/context', [TransactionInsightController::class, 'context'])->whereUuid('transaction');
Route::patch('/transactions/{transaction}', [TransactionController::class, 'update'])->whereUuid('transaction');
Route::post('/transactions/{transaction}/void', [TransactionController::class, 'void'])->whereUuid('transaction');
Route::post('/transactions/{transaction}/correct', [TransactionController::class, 'correct'])->whereUuid('transaction');
Route::post('/transactions/{transaction}/compensations', [CompensationController::class, 'store'])->whereUuid('transaction');
Route::delete('/transactions/{transaction}/compensations/{other}', [CompensationController::class, 'destroy'])->whereUuid(['transaction', 'other']);
Route::post('/transactions/{transaction}/duplicates/{other}/dismiss', [DismissalController::class, 'duplicate'])->whereUuid(['transaction', 'other']);
Route::post('/transactions/{transaction}/compensation-proposals/{expense}/dismiss', [DismissalController::class, 'compensation'])->whereUuid(['transaction', 'expense']);
Route::get('/tax-report', [TaxReportController::class, 'show']);
