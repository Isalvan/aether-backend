<?php

namespace Platform\Mcp\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Platform\Applications\ApplicationAccess;
use Platform\Identity\Models\User;
use Platform\Mcp\McpScopes;
use Symfony\Component\HttpFoundation\Response;

/**
 * Acceso a un servidor MCP: solo con un token personal de esa aplicación (nunca con la cookie
 * de sesión), de una cuenta activa y con la aplicación disponible y activada.
 */
class EnsureMcpAccess
{
    public function __construct(private ApplicationAccess $access) {}

    public function handle(Request $request, Closure $next, string $application): Response
    {
        $user = $request->user();
        $token = $user instanceof User ? $user->currentAccessToken() : null;
        if (! $user instanceof User || ! $token instanceof PersonalAccessToken) {
            return response()->json(['message' => 'Se requiere un token MCP válido.'], 401);
        }
        if (! $user->isActive()) {
            return response()->json(['message' => 'La cuenta no está activa.'], 401);
        }
        if (! $user->tokenCan(McpScopes::read($application))) {
            return response()->json(['message' => 'El token no es de esta aplicación.'], 403);
        }
        $catalog = $this->access->catalogFor($user)->where('key', $application)->first();
        if ($catalog === null || ! $this->access->hasAccess($user, $catalog)) {
            return response()->json(['message' => 'No tienes acceso a esta aplicación.'], 403);
        }

        return $next($request);
    }
}
