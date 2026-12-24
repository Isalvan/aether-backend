<?php

// Widgets de escritorio: solo token Bearer (MCP de la aplicación), sin sesión ni cookies.
use Flowt\Overview\Http\Controllers\DesktopWidgetController;
use Illuminate\Support\Facades\Route;

Route::match(['GET', 'OPTIONS'], '/widget/flowt/summary', [DesktopWidgetController::class, 'show'])
    ->middleware(['widget.cors', 'auth:sanctum', 'mcp.access:flowt', 'throttle:mcp']);
