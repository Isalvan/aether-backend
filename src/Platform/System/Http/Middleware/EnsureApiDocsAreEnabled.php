<?php

namespace Platform\System\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Swagger UI y la especificación OpenAPI solo se sirven con platform.api_docs.enabled (por defecto, fuera de
 * producción). En producción responden 404 para no publicar un mapa interactivo de la API.
 */
class EnsureApiDocsAreEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('platform.api_docs.enabled'), 404);

        return $next($request);
    }
}
