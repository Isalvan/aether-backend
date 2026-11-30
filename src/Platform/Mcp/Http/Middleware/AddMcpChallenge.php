<?php

namespace Platform\Mcp\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Platform\Mcp\OAuth\AuthorizationServer;
use Symfony\Component\HttpFoundation\Response;

/** Un 401 en /mcp/{app} indica dónde están los metadatos OAuth (RFC 9728) para que el cliente MCP se conecte solo. */
class AddMcpChallenge
{
    public function __construct(private AuthorizationServer $server) {}

    public function handle(Request $request, Closure $next, string $application): Response
    {
        $response = $next($request);
        if ($response->getStatusCode() === 401) {
            $response->headers->set('WWW-Authenticate', $this->server->challenge($application));
        }

        return $response;
    }
}
