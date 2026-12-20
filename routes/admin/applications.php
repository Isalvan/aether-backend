<?php

use Illuminate\Support\Facades\Route;
use Platform\Applications\Http\Controllers\Admin\ApplicationAccessController;
use Platform\Applications\Http\Controllers\Admin\ApplicationController;
use Platform\Applications\Http\Controllers\Admin\ApplicationImageController;

Route::get('/applications', [ApplicationController::class, 'index']);
Route::post('/applications', [ApplicationController::class, 'store']);
Route::get('/applications/{application}', [ApplicationController::class, 'show'])->whereUuid('application');
Route::patch('/applications/{application}', [ApplicationController::class, 'update'])->whereUuid('application');
Route::post('/applications/{application}/images/{kind}', [ApplicationImageController::class, 'store'])
    ->whereUuid('application')->whereIn('kind', ['icon', 'background']);
Route::delete('/applications/{application}/images/{kind}', [ApplicationImageController::class, 'destroy'])
    ->whereUuid('application')->whereIn('kind', ['icon', 'background']);
Route::get('/applications/{application}/users', [ApplicationAccessController::class, 'index'])->whereUuid('application');
Route::put('/applications/{application}/users/{user}', [ApplicationAccessController::class, 'grant'])
    ->whereUuid('application')->whereUuid('user')->withTrashed();
Route::delete('/applications/{application}/users/{user}', [ApplicationAccessController::class, 'revoke'])
    ->whereUuid('application')->whereUuid('user')->withTrashed();
Route::get('/users/{user}/applications', [ApplicationAccessController::class, 'forUser'])->whereUuid('user')->withTrashed();
