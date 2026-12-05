<?php

namespace App\Providers;

use Flowt\Contracts\WalletDirectory;
use Flowt\Wallets\EloquentWalletDirectory;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(WalletDirectory::class, EloquentWalletDirectory::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('auth', function (Request $request) {
            $limits = [Limit::perMinute(10)->by($request->ip())];
            $email = $request->input('email');
            $email = is_string($email) ? strtolower(trim($email)) : '';

            if ($email !== '') {
                $limits[] = Limit::perMinute(5)->by('email:'.hash('sha256', $email));
            }

            return $limits;
        });

        // Las rutas autenticadas se consultan a menudo: límite amplio y por cuenta, no por IP.
        // Operaciones sensibles de la cuenta propia (contraseña, sesiones, identidades).
        RateLimiter::for('sensitive', function ($request) {
            return Limit::perMinute(6)->by($request->user()?->getAuthIdentifier() ?: $request->ip());
        });

        RateLimiter::for('session', function ($request) {
            return Limit::perMinute(120)->by($request->user()?->getAuthIdentifier() ?: $request->ip());
        });

        // Servidores MCP: un asistente encadena llamadas; límite por cuenta.
        RateLimiter::for('mcp', function ($request) {
            return Limit::perMinute(120)->by($request->user()?->getAuthIdentifier() ?: $request->ip());
        });

        // OAuth de los servidores MCP: endpoints públicos, límite por IP.
        RateLimiter::for('oauth', function ($request) {
            return Limit::perMinute(30)->by($request->ip());
        });

        // Los tokens personales solo existen para los servidores MCP: en el resto de la API
        // se ignoran y solo vale la sesión del frontend.
        Sanctum::getAccessTokenFromRequestUsing(
            fn (Request $request): ?string => $request->is('mcp/*') ? $request->bearerToken() : null,
        );
    }
}
