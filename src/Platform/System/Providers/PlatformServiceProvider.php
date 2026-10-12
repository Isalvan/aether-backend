<?php

namespace Platform\System\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Platform\Identity\Commands\DisableUserCommand;
use Platform\Identity\Commands\EnableUserCommand;
use Platform\Identity\Commands\InviteUserCommand;
use Platform\System\Http\Controllers\HealthCheckController;

class PlatformServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->registerRoutes();

        if ($this->app->runningInConsole()) {
            $this->commands([
                DisableUserCommand::class,
                EnableUserCommand::class,
                InviteUserCommand::class,
            ]);
        }
    }

    protected function registerRoutes(): void
    {
        Route::prefix('api/v1')
            ->group(function () {
                Route::get('/health', HealthCheckController::class);
            });
    }
}
