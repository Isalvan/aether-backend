<?php

namespace Platform\Identity\Sessions;

use Illuminate\Support\Facades\Cache;

/**
 * Ids of sessions closed with "Cerrar sesión".
 *
 * Invalidating a session deletes it from the store, but a request of the same browser that
 * was already running (the apps load several resources at once) saves its own copy at the end,
 * still signed in, under the old id, and the cookie brings it back. While the session could
 * still be alive, that id is no longer accepted (see EnsureAccountSessionIsValid).
 */
class LoggedOutSessions
{
    public static function forget(string $sessionId): void
    {
        Cache::put(self::key($sessionId), true, now()->addMinutes(max(1, (int) config('session.lifetime'))));
    }

    public static function contains(string $sessionId): bool
    {
        return Cache::has(self::key($sessionId));
    }

    private static function key(string $sessionId): string
    {
        return 'identity:logged-out-session:'.hash('sha256', $sessionId);
    }
}
