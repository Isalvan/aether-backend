<?php

namespace Platform\Identity\Http;

use Illuminate\Contracts\Session\Session;
use Platform\Identity\Models\User;

class GoogleReauthentication
{
    public const TTL_SECONDS = 300;

    private const SESSION_KEY = 'auth.google_reauthenticated_at';

    public static function record(Session $session, User $user): void
    {
        $session->put(self::SESSION_KEY, ['user_id' => $user->id, 'at' => now()->getTimestamp()]);
    }

    public static function consume(Session $session, User $user): bool
    {
        $confirmation = $session->get(self::SESSION_KEY);
        self::forget($session);
        if (! is_array($confirmation) || ($confirmation['user_id'] ?? null) !== $user->id
            || ! is_int($at = $confirmation['at'] ?? null)) {
            return false;
        }

        $age = now()->getTimestamp() - $at;

        return $age >= 0 && $age <= self::TTL_SECONDS;
    }

    public static function forget(Session $session): void
    {
        $session->forget(self::SESSION_KEY);
    }
}
