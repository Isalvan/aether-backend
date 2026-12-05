<?php

namespace Platform\System\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Oculta Swagger UI y la especificación OpenAPI cuando la documentación está desactivada
 * (por defecto en producción): responde 404, como si la ruta no existiera.
 */
class EnsureApiDocsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('l5-swagger.defaults.enabled'), 404);

        return $next($request);
    }
}
