<?php

namespace Platform\System\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * CORS de los widgets de escritorio (Seelen UI y similares), que llaman desde un webview con su propio
 * origen. Solo se autentican con token Bearer, nunca con cookies: por eso basta un origen comodín sin
 * credenciales. La petición previa (OPTIONS) se responde aquí, antes de la autenticación.
 */
class AllowDesktopWidgetCors
{
    private const HEADERS = [
        'Access-Control-Allow-Origin' => '*',
        'Access-Control-Allow-Methods' => 'GET, OPTIONS',
        'Access-Control-Allow-Headers' => 'Authorization, Accept, Content-Type',
        'Access-Control-Max-Age' => '600',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $request->isMethod('OPTIONS') ? response()->noContent() : $next($request);
        foreach (self::HEADERS as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }
}
