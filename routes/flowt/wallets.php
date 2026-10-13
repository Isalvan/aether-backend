<?php

use Flowt\Wallets\Http\Controllers\WalletController;
use Illuminate\Support\Facades\Route;

Route::get('/wallets', [WalletController::class, 'index']);
Route::post('/wallets', [WalletController::class, 'store']);
Route::put('/wallets/order', [WalletController::class, 'order']);
Route::get('/wallets/{wallet}', [WalletController::class, 'show'])->whereUuid('wallet');
Route::patch('/wallets/{wallet}', [WalletController::class, 'update'])->whereUuid('wallet');
Route::delete('/wallets/{wallet}', [WalletController::class, 'destroy'])->whereUuid('wallet');
