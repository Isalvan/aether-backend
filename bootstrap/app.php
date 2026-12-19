<?php

use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery as BasePreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Platform\Applications\Http\Middleware\EnsureApplicationAccess;
use Platform\Identity\Http\Middleware\EnsureAccountSessionIsValid;
use Platform\Mcp\Http\Middleware\EnsureMcpAccess;
use Platform\System\Http\Middleware\AllowDesktopWidgetCors;
use Platform\System\Http\Middleware\AssignCorrelationId;
use Platform\System\Http\Middleware\PreventRequestForgery;
use Sentry\Laravel\Integration;
use Zenith\Shared\Http\Middleware\NotifyZenithChanges;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::group([], base_path('routes/oauth.php'));
            Route::group([], base_path('routes/widgets.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        // Nombre de la cookie XSRF configurable (SESSION_XSRF_COOKIE); el grupo api lo toma de config/sanctum.php.
        $middleware->web(replace: [BasePreventRequestForgery::class => PreventRequestForgery::class]);
        $middleware->prepend(AssignCorrelationId::class);
        // No hay página de login: un anónimo recibe 401 en lugar de una redirección.
        $middleware->redirectGuestsTo(fn (): ?string => null);
        $middleware->alias([
            'account.session' => EnsureAccountSessionIsValid::class,
            'app.access' => EnsureApplicationAccess::class,
            'mcp.access' => EnsureMcpAccess::class,
            'zenith.changes' => NotifyZenithChanges::class,
            'widget.cors' => AllowDesktopWidgetCors::class,
        ]);
        // Laravel adelanta la autenticación por prioridad; la sesión de cuenta debe evaluarse antes
        // para invalidar también las sesiones de cuentas eliminadas.
        $middleware->prependToPriorityList(
            before: AuthenticatesRequests::class,
            prepend: EnsureAccountSessionIsValid::class,
        );
        $middleware->appendToPriorityList(
            after: AuthenticatesRequests::class,
            append: EnsureApplicationAccess::class,
        );
        $middleware->appendToPriorityList(
            after: AuthenticatesRequests::class,
            append: EnsureMcpAccess::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Sin DSN configurado no se envía nada; con DSN, todo pasa por SentryScrubber.
        Integration::handles($exceptions);
        // La API responde siempre en JSON, aunque el cliente no envíe Accept: application/json.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
