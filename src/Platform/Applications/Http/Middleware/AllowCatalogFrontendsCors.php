<?php

namespace Platform\Applications\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Platform\Applications\CatalogFrontends;
use Symfony\Component\HttpFoundation\Response;

/**
 * Añade a los orígenes CORS permitidos los frontends del catálogo de aplicaciones.
 *
 * Va antes de HandleCors, que lee config('cors') en cada petición. Solo consulta el catálogo cuando
 * la petición trae un Origin que no está ya en CORS_ALLOWED_ORIGINS.
 */
class AllowCatalogFrontendsCors
{
    public function handle(Request $request, Closure $next): Response
    {
        $origin = $request->headers->get('Origin');
        /** @var list<string> $allowed */
        $allowed = (array) config('cors.allowed_origins', []);

        if (is_string($origin) && $origin !== '' && ! in_array($origin, $allowed, true)
            && in_array(strtolower($origin), CatalogFrontends::origins(), true)) {
            config(['cors.allowed_origins' => [...$allowed, $origin]]);
        }

        return $next($request);
    }
}
