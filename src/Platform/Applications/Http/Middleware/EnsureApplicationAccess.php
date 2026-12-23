<?php

namespace Platform\Applications\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Platform\Applications\ApplicationAccess;
use Platform\Identity\Models\User;
use Symfony\Component\HttpFoundation\Response;

class EnsureApplicationAccess
{
    public function __construct(private ApplicationAccess $access) {}

    public function handle(Request $request, Closure $next, string $key): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['message' => 'Se requiere una sesión válida.'], 401);
        }

        $application = $this->access->catalogFor($user)->where('key', $key)->first();
        if ($application === null || ! $this->access->hasAccess($user, $application)) {
            return response()->json(['message' => 'No tienes acceso a esta aplicación.'], 403);
        }

        // Verla en la portada del Hub no es entrar en ella.
        if (! $request->routeIs('hub-card.*')) {
            $this->access->recordFirstUse($user, $application);
        }

        return $next($request);
    }
}
