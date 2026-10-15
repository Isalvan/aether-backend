<?php

namespace App\Providers;

use Flowt\Contracts\WalletDirectory;
use Flowt\Wallets\EloquentWalletDirectory;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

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
        RateLimiter::for('auth', function ($request) {
            return Limit::perMinute(10)->by($request->ip());
        });

        // Las rutas autenticadas se consultan a menudo: límite amplio y por cuenta, no por IP.
        // Operaciones sensibles de la cuenta propia (contraseña, sesiones, identidades).
        RateLimiter::for('sensitive', function ($request) {
            return Limit::perMinute(6)->by($request->user()?->getAuthIdentifier() ?: $request->ip());
        });

        RateLimiter::for('session', function ($request) {
            return Limit::perMinute(120)->by($request->user()?->getAuthIdentifier() ?: $request->ip());
        });
    }
}
