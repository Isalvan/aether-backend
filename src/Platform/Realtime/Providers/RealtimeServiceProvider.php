<?php

namespace Platform\Realtime\Providers;

use Illuminate\Console\Events\CommandFinished;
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
        require base_path('routes/channels.php');

        // Tras enviar la respuesta: un servidor de websockets lento no retiene la petición.
        $this->app->terminating(fn () => $this->app->make(NotifyChange::class)->flush());
        Event::listen(CommandFinished::class, fn () => $this->app->make(NotifyChange::class)->flush());
    }
}
