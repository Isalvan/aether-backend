<?php

use Flowt\Reviews\Http\Controllers\ReviewController;
use Illuminate\Support\Facades\Route;

Route::get('/reviews/pending', [ReviewController::class, 'pending']);
Route::get('/reviews/configuration', [ReviewController::class, 'configuration']);
Route::get('/reviews/related', [ReviewController::class, 'related']);
Route::get('/reviews/history', [ReviewController::class, 'history']);
Route::post('/reviews/{review}/revert', [ReviewController::class, 'revert'])->whereUuid('review');
Route::get('/reviews/questions', [ReviewController::class, 'questions']);
Route::post('/reviews/questions', [ReviewController::class, 'ask']);
Route::post('/reviews/questions/answer', [ReviewController::class, 'answer']);
Route::put('/reviews/category-wallets/{category}', [ReviewController::class, 'categoryWallet'])->whereUuid('category');
Route::get('/transactions/{transaction}/review', [ReviewController::class, 'context'])->whereUuid('transaction');
Route::post('/transactions/{transaction}/review', [ReviewController::class, 'apply'])->whereUuid('transaction');
Route::post('/transactions/{transaction}/review/preview', [ReviewController::class, 'preview'])->whereUuid('transaction');
Route::post('/transactions/{transaction}/review/defer', [ReviewController::class, 'defer'])->whereUuid('transaction');
Route::post('/transactions/{transaction}/edit', [ReviewController::class, 'edit'])->whereUuid('transaction');
