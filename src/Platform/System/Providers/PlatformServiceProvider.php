<?php

namespace Platform\System\Providers;

use Automation\Penalties\Commands\ImportPenaltyHistoryCommand;
use Flowt\Imports\Commands\ImportFlowtCommand;
use Flowt\Subscriptions\Commands\SyncSubscriptionWalletsCommand;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Platform\Events\Broker\RabbitMqConnection;
use Platform\Events\Commands\ConsumeEventsCommand;
use Platform\Events\Commands\PruneEventsCommand;
use Platform\Events\Commands\PublishOutboxCommand;
use Platform\Events\Commands\SetupEventsCommand;
use Platform\Identity\Commands\DisableUserCommand;
use Platform\Identity\Commands\EnableUserCommand;
use Platform\Identity\Commands\GrantAdminCommand;
use Platform\Identity\Commands\InviteUserCommand;
use Platform\Identity\Commands\RevokeAdminCommand;
use Platform\Identity\Enums\UserRole;
use Platform\Identity\Models\User;
use Platform\Mcp\Commands\IssueMcpTokenCommand;
use Platform\Notifications\Commands\PruneNotificationsCommand;
use Platform\System\Commands\SeedDemoCommand;
use Platform\System\Http\Controllers\HealthCheckController;
use Zenith\Compliance\Commands\EvaluateComplianceCommand;
use Zenith\Imports\Commands\ImportZenithCommand;
use Zenith\Push\Commands\SendPushRemindersCommand;
use Zenith\Push\Commands\SendRestAlarmsCommand;
use Zenith\Reminders\Commands\SendTrainingRemindersCommand;

class PlatformServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Una conexión por proceso: los workers la reutilizan entre mensajes.
        $this->app->singleton(RabbitMqConnection::class);
    }

    public function boot(): void
    {
        $this->registerRoutes();

        // Permiso global de administración. No concede acceso a datos privados de otros módulos.
        Gate::define('platform.admin', fn (User $user): bool => $user->isActive() && $user->role === UserRole::ADMIN);

        if ($this->app->runningInConsole()) {
            $this->commands([
                ConsumeEventsCommand::class,
                DisableUserCommand::class,
                EnableUserCommand::class,
                EvaluateComplianceCommand::class,
                GrantAdminCommand::class,
                InviteUserCommand::class,
                IssueMcpTokenCommand::class,
                ImportZenithCommand::class,
                SeedDemoCommand::class,
                PruneEventsCommand::class,
                PruneNotificationsCommand::class,
                PublishOutboxCommand::class,
                SetupEventsCommand::class,
                SendTrainingRemindersCommand::class,
                SendPushRemindersCommand::class,
                SendRestAlarmsCommand::class,
                ImportFlowtCommand::class,
                ImportPenaltyHistoryCommand::class,
                SyncSubscriptionWalletsCommand::class,
                RevokeAdminCommand::class,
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
