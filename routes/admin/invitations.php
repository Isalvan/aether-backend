<?php

use Illuminate\Support\Facades\Route;
use Platform\Identity\Http\Controllers\Admin\InvitationController;

Route::get('/invitations', [InvitationController::class, 'index']);
Route::post('/invitations', [InvitationController::class, 'store']);
Route::delete('/invitations/{invitation}', [InvitationController::class, 'destroy']);
