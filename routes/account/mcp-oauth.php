<?php

// Pantalla de consentimiento y aplicaciones conectadas por OAuth a los servidores MCP (Platform\Mcp\OAuth).
use Illuminate\Support\Facades\Route;
use Platform\Mcp\Http\Controllers\McpConnectionController;

Route::post('/mcp-oauth/preview', [McpConnectionController::class, 'preview']);
Route::post('/mcp-oauth/decision', [McpConnectionController::class, 'decision'])->middleware('throttle:sensitive');
Route::get('/mcp-connections', [McpConnectionController::class, 'index']);
Route::delete('/mcp-connections/{connection}', [McpConnectionController::class, 'destroy'])->middleware('throttle:sensitive');
