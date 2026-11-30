<?php

// OAuth 2.1 de los servidores MCP (Platform\Mcp\OAuth): públicos, sin sesión ni CSRF.
use Illuminate\Support\Facades\Route;
use Platform\Mcp\Http\Controllers\OAuthController;

Route::middleware('throttle:oauth')->group(function () {
    Route::get('/.well-known/oauth-protected-resource/mcp/{application}', [OAuthController::class, 'protectedResource']);
    Route::get('/.well-known/oauth-authorization-server/{suffix?}', [OAuthController::class, 'authorizationServer'])->where('suffix', '.*');
    Route::get('/oauth/authorize', [OAuthController::class, 'authorize']);
    Route::post('/oauth/register', [OAuthController::class, 'register']);
    Route::post('/oauth/token', [OAuthController::class, 'token']);
    Route::post('/oauth/revoke', [OAuthController::class, 'revoke']);
});
