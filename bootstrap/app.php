<?php

use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Platform\Identity\Http\Middleware\EnsureAccountSessionIsValid;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        $middleware->alias([
            'account.session' => EnsureAccountSessionIsValid::class,
        ]);
        // Laravel adelanta la autenticación por prioridad; la sesión de cuenta debe evaluarse antes
        // para invalidar también las sesiones de cuentas eliminadas.
        $middleware->prependToPriorityList(
            before: AuthenticatesRequests::class,
            prepend: EnsureAccountSessionIsValid::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
