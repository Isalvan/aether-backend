<?php

namespace Platform\Mcp\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Platform\Mcp\McpScopes;
use Platform\Mcp\OAuth\AuthorizationServer;
use Platform\Mcp\OAuth\OAuthError;

/**
 * Endpoints públicos del OAuth de los servidores MCP (sin sesión): descubrimiento, registro de clientes, tokens y
 * revocación. /oauth/authorize solo lleva al usuario a la pantalla de consentimiento de la aplicación, que valida y
 * responde con su sesión por /api/v1/account/mcp-oauth.
 */
class OAuthController
{
    public function __construct(private AuthorizationServer $server) {}

    public function protectedResource(string $path): JsonResponse
    {
        $application = str_starts_with($path, 'mcp/') ? substr($path, 4) : '';
        abort_unless(in_array($application, McpScopes::APPLICATIONS, true), 404);

        return response()->json($this->server->resourceMetadata($application));
    }

    public function authorizationServer(): JsonResponse
    {
        return response()->json($this->server->metadata());
    }

    public function authorize(Request $request): RedirectResponse|JsonResponse
    {
        $application = $this->server->applicationFor($request->query());
        if ($application === null) {
            return response()->json((new OAuthError('invalid_target', 'El recurso solicitado no es un servidor MCP de Aether'))->payload(), 400);
        }
        $consent = config('platform.mcp.consent_urls.'.$application);
        if (! is_string($consent) || $consent === '') {
            return response()->json(['error' => 'temporarily_unavailable', 'error_description' => 'La pantalla de consentimiento de '.$application.' no está configurada'], 503);
        }
        $query = (string) $request->server('QUERY_STRING', '');

        return redirect()->away($consent.($query === '' ? '' : (str_contains($consent, '?') ? '&' : '?').$query));
    }

    public function register(Request $request): JsonResponse
    {
        return $this->run(fn (): JsonResponse => response()->json($this->server->register($request->json()->all()), 201));
    }

    public function token(Request $request): JsonResponse
    {
        return $this->run(fn (): JsonResponse => response()->json($this->server->token($request->all()), 200, ['Pragma' => 'no-cache']));
    }

    public function revoke(Request $request): JsonResponse
    {
        return $this->run(function () use ($request): JsonResponse {
            $this->server->revoke($request->all());

            return response()->json((object) []);
        });
    }

    /** @param callable(): JsonResponse $operation */
    private function run(callable $operation): JsonResponse
    {
        try {
            $response = $operation();
        } catch (OAuthError $error) {
            $response = response()->json($error->payload(), $error->status);
        }

        return $response->header('Cache-Control', 'no-store');
    }
}
