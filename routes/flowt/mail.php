<?php

use Flowt\Mail\Http\Controllers\BankEmailController;
use Flowt\Mail\Http\Controllers\GmailConnectionController;
use Flowt\Mail\Http\Controllers\MailSettingsController;
use Illuminate\Support\Facades\Route;

Route::prefix('mail')->group(function (): void {
    Route::get('/settings', [MailSettingsController::class, 'show']);
    Route::put('/settings', [MailSettingsController::class, 'update']);
    Route::post('/gmail/connect', [GmailConnectionController::class, 'connect'])->middleware('throttle:sensitive');
    Route::get('/gmail/callback', [GmailConnectionController::class, 'callback']);
    Route::delete('/gmail', [GmailConnectionController::class, 'disconnect'])->middleware('throttle:sensitive');
    Route::get('/emails', [BankEmailController::class, 'index']);
    Route::get('/emails/{email}', [BankEmailController::class, 'show'])->whereUuid('email');
    Route::post('/emails/{email}/retry', [BankEmailController::class, 'retry'])->whereUuid('email');
    Route::post('/emails/{email}/approve', [BankEmailController::class, 'approve'])->whereUuid('email');
    Route::post('/emails/{email}/discard', [BankEmailController::class, 'discard'])->whereUuid('email');
});
