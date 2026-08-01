<?php

namespace Platform\System\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class PlatformServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->registerRoutes();
    }

    protected function registerRoutes(): void
    {
        Route::prefix('api/v1')
            ->group(function () {
                Route::get('/health', \Platform\System\Http\Controllers\HealthCheckController::class);
            });
    }
}
