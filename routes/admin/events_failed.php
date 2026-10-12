<?php

use Illuminate\Support\Facades\Route;
use Platform\Events\Http\Controllers\Admin\EventSummaryController;
use Platform\Events\Http\Controllers\Admin\FailedMessageController;

Route::get('/events/summary', EventSummaryController::class);
Route::get('/events/failed', [FailedMessageController::class, 'index']);
Route::post('/events/failed/{consumer}/{messageId}/reprocess', [FailedMessageController::class, 'reprocess'])
    ->where('consumer', '[a-z0-9_.-]+')->whereUuid('messageId');
Route::delete('/events/failed/{consumer}/{messageId}', [FailedMessageController::class, 'discard'])
    ->where('consumer', '[a-z0-9_.-]+')->whereUuid('messageId');
