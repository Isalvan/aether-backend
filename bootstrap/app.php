<?php

use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Platform\Applications\Http\Middleware\AllowCatalogFrontendsCors;
use Platform\Applications\Http\Middleware\EnsureApplicationAccess;
use Platform\Identity\Http\Middleware\EnsureAccountSessionIsValid;
use Platform\Mcp\Http\Middleware\EnsureMcpAccess;
use Platform\System\Http\Middleware\AllowDesktopWidgetCors;
use Platform\System\Http\Middleware\AssignCorrelationId;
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
        // Sin statefulApi(): las rutas de la API ya llevan el grupo web (cookies, sesión y CSRF).
        // Con los dos, la sesión se arrancaba dos veces por petición: cada una estrenaba id y copia
        // de la sesión, y cerrar sesión solo borraba la última (las anteriores seguían valiendo).
        // Caddy (en Docker) es el único que llega a la app: fiarse de su X-Forwarded-For para ver la IP real.
        // Sin esto todos los clientes comparten la IP de Caddy, y con ella el límite de intentos de login.
        // Solo X-Forwarded-For: Caddy la reescribe, pero deja pasar otras X-Forwarded-* (Port, Prefix) del cliente.
        $middleware->trustProxies(
            at: ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '127.0.0.1'],
            headers: Request::HEADER_X_FORWARDED_FOR,
        );
        $middleware->prepend(AssignCorrelationId::class);
        // Los frontends del catálogo de aplicaciones entran en CORS sin tocar CORS_ALLOWED_ORIGINS.
        $middleware->prepend(AllowCatalogFrontendsCors::class);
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
