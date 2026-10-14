<?php

namespace Platform\Realtime\Providers;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Platform\Realtime\Actions\NotifyChange;

class RealtimeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(NotifyChange::class);
    }

    public function boot(): void
    {
        Event::listen(RequestHandled::class, fn () => $this->app->make(NotifyChange::class)->flush());
        Event::listen(CommandFinished::class, fn () => $this->app->make(NotifyChange::class)->flush());
    }
}
