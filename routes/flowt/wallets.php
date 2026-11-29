<?php

use Flowt\Wallets\Http\Controllers\WalletController;
use Flowt\Wallets\Http\Controllers\WalletDebtController;
use Flowt\Wallets\Http\Controllers\WalletReconcileController;
use Illuminate\Support\Facades\Route;

Route::get('/wallets', [WalletController::class, 'index']);
Route::post('/wallets', [WalletController::class, 'store']);
Route::put('/wallets/order', [WalletController::class, 'order']);
Route::get('/wallets/{wallet}', [WalletController::class, 'show'])->whereUuid('wallet');
Route::patch('/wallets/{wallet}', [WalletController::class, 'update'])->whereUuid('wallet');
Route::delete('/wallets/{wallet}', [WalletController::class, 'destroy'])->whereUuid('wallet');
Route::post('/wallets/{wallet}/close', [WalletController::class, 'close'])->whereUuid('wallet');
Route::post('/wallets/{wallet}/top-up', [WalletDebtController::class, 'topUp'])->whereUuid('wallet');
Route::post('/wallets/{wallet}/reconcile', [WalletReconcileController::class, 'store'])->whereUuid('wallet');
Route::post('/wallets/{wallet}/loan', [WalletDebtController::class, 'loan'])->whereUuid('wallet');
Route::post('/wallets/{wallet}/debt/settle', [WalletDebtController::class, 'settle'])->whereUuid('wallet');
Route::post('/wallets/{wallet}/cash-withdrawal', [WalletDebtController::class, 'cashWithdrawal'])->whereUuid('wallet');
