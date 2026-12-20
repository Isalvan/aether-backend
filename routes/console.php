<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Limpieza diaria (UTC): eventos ya publicados, registros de mensajes consumidos y notificaciones caducadas.
Schedule::command('aether:events:prune')->dailyAt('03:00')->withoutOverlapping(30);
Schedule::command('aether:notifications:prune')->dailyAt('03:10')->withoutOverlapping(30);
// Las bajas programadas de suscripciones pasan a ser efectivas con el cambio de día local de cada usuario:
// cada cuarto de hora cubre todos los husos (enteros, de media hora y de 45 minutos).
Schedule::command('flowt:subscriptions:sync')->everyFifteenMinutes()->withoutOverlapping(15);
Schedule::command('zenith:compliance:evaluate')->hourly()->withoutOverlapping(30);
// Recordatorios a la hora local de cada cuenta: cada cuarto de hora cubre todos los husos.
Schedule::command('zenith:reminders:send')->everyFifteenMinutes()->withoutOverlapping(15);
// Recordatorio push (como el Worker original): ventana de 10 minutos tras la hora elegida.
Schedule::command('zenith:push:reminders')->everyFiveMinutes()->withoutOverlapping(10)->runInBackground();
Schedule::command('flowt:mail:sync')->everyFiveMinutes()->withoutOverlapping(15)->runInBackground();
Schedule::command('flowt:mail:prune')->dailyAt('03:20')->withoutOverlapping(30);
Schedule::command('flowt:mail:watch-renew')->dailyAt('03:30')->withoutOverlapping(30)->runInBackground();
// Marca «Renta» del histórico: cada pasada revisa como mucho 300 movimientos por cuenta; sin pendientes no llama a la IA.
Schedule::command('flowt:tax:review')->hourly()->withoutOverlapping(30)->runInBackground();
