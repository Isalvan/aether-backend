<?php

// OAuth 2.1 de los servidores MCP (Platform\Mcp\OAuth): públicos, sin sesión ni CSRF.
use Illuminate\Support\Facades\Route;
use Platform\Mcp\Http\Controllers\OAuthController;

Route::middleware('throttle:oauth')->group(function () {
    // laravel/mcp construye el WWW-Authenticate de los 401 de /mcp/{app} con este nombre de ruta.
    Route::get('/.well-known/oauth-protected-resource/{path}', [OAuthController::class, 'protectedResource'])
        ->where('path', '.*')->name('mcp.oauth.protected-resource.nested');
    Route::get('/.well-known/oauth-authorization-server/{suffix?}', [OAuthController::class, 'authorizationServer'])->where('suffix', '.*');
    Route::get('/oauth/authorize', [OAuthController::class, 'authorize']);
    Route::post('/oauth/register', [OAuthController::class, 'register']);
    Route::post('/oauth/token', [OAuthController::class, 'token']);
    Route::post('/oauth/revoke', [OAuthController::class, 'revoke']);
});
