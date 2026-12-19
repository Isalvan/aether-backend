<?php

namespace Platform\Identity\Http\Middleware;

use Closure;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Platform\Identity\Models\User;
use Platform\Identity\Sessions\LoggedOutSessions;
use Symfony\Component\HttpFoundation\Response;

class EnsureAccountSessionIsValid
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var SessionGuard $guard */
        $guard = Auth::guard('web');
        $authenticatedUser = $guard->user();

        if ($authenticatedUser === null && ! $request->session()->has($guard->getName())) {
            return $next($request);
        }

        // Consultar la cuenta actual también cuando el guard conserva un modelo en memoria.
        $user = $authenticatedUser !== null
            ? User::find($authenticatedUser->getAuthIdentifier())
            : null;

        if ($user === null
            || ! $user->isActive()
            || LoggedOutSessions::contains($request->session()->getId())
            || $request->session()->get('session_version') !== $user->session_version
        ) {
            $guard->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return $next($request);
    }
}
