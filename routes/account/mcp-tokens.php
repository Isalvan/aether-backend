<?php

// Tokens personales para los servidores MCP (Platform\Mcp).
use Illuminate\Support\Facades\Route;
use Platform\Mcp\Http\Controllers\McpTokenController;

Route::get('/mcp-tokens', [McpTokenController::class, 'index']);
Route::post('/mcp-tokens', [McpTokenController::class, 'store'])->middleware('throttle:sensitive');
Route::delete('/mcp-tokens/{token}', [McpTokenController::class, 'destroy'])->middleware('throttle:sensitive');
