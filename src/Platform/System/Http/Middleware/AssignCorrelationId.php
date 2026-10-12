<?php

namespace Platform\System\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Platform\Events\Correlation;
use Symfony\Component\HttpFoundation\Response;

/**
 * Da a cada petición un identificador de correlación: aparece en los logs, en los eventos
 * que la petición registre, en Sentry y en la cabecera de respuesta, para seguir un fallo de punta a punta.
 */
class AssignCorrelationId
{
    public const HEADER = 'X-Correlation-Id';

    public function handle(Request $request, Closure $next): Response
    {
        $incoming = $request->headers->get(self::HEADER);
        // Solo se acepta un UUID: cualquier otro valor del cliente se ignora y no llega a los logs.
        if (is_string($incoming) && Str::isUuid($incoming)) {
            Correlation::set(strtolower($incoming));
        }

        $response = $next($request);
        $response->headers->set(self::HEADER, Correlation::current());

        return $response;
    }
}
