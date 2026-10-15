<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Limpieza diaria (UTC): eventos ya publicados, registros de mensajes consumidos y notificaciones caducadas.
Schedule::command('aether:events:prune')->dailyAt('03:00')->withoutOverlapping();
Schedule::command('aether:notifications:prune')->dailyAt('03:10')->withoutOverlapping();
Schedule::command('zenith:compliance:evaluate')->hourly()->withoutOverlapping();
