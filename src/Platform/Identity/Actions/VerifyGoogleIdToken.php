<?php

namespace Platform\Identity\Actions;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Socialite\Two\User as GoogleUser;
use Platform\Identity\Exceptions\GoogleAuthException;
use Throwable;

/**
 * Comprueba un ID token de Google obtenido de forma nativa (la app Android lo pide con
 * Credential Manager, porque Google no deja iniciar sesión dentro de un WebView) y lo
 * convierte en el mismo perfil que devolvería Socialite en el flujo por redirección.
 *
 * La firma, la caducidad y el emisor los comprueba Google en su endpoint tokeninfo; aquí
 * se exige además que el token se emitiera para uno de nuestros clientes OAuth.
 */
class VerifyGoogleIdToken
{
    public const TOKENINFO_URL = 'https://oauth2.googleapis.com/tokeninfo';

    private const ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];

    private const REAUTH_MAX_TOKEN_AGE_SECONDS = 300;

    /** Margen para relojes desfasados entre Google y el servidor. */
    private const CLOCK_SKEW_SECONDS = 60;

    public function execute(string $idToken, bool $reauthenticate = false): GoogleUser
    {
        try {
            $response = Http::timeout(10)->acceptJson()->get(self::TOKENINFO_URL, ['id_token' => $idToken]);
        } catch (Throwable) {
            throw new GoogleAuthException('provider_error');
        }
        if (! $response->ok() || ! is_array($claims = $response->json())) {
            throw new GoogleAuthException('provider_error');
        }

        $now = now();
        $audience = (string) ($claims['aud'] ?? '');
        $expires = (int) ($claims['exp'] ?? 0);
        if (! in_array($audience, self::audiences(), true)
            || ! in_array($claims['iss'] ?? null, self::ISSUERS, true)
            || $expires <= $now->getTimestamp()) {
            throw new GoogleAuthException('provider_error');
        }

        if ($reauthenticate) {
            $issuedAt = $claims['iat'] ?? null;
            $issuedAt = is_int($issuedAt) || is_string($issuedAt) ? filter_var($issuedAt, FILTER_VALIDATE_INT) : false;
            if ($issuedAt === false || $issuedAt > $now->getTimestamp() + self::CLOCK_SKEW_SECONDS
                || $issuedAt < $now->getTimestamp() - self::REAUTH_MAX_TOKEN_AGE_SECONDS
                || ! Cache::add('auth:google:reauth:'.hash('sha256', $idToken), true, $now->copy()->setTimestamp($expires))) {
                throw new GoogleAuthException('provider_error');
            }
        }

        $profile = new GoogleUser;
        $profile->id = (string) ($claims['sub'] ?? '');
        $profile->email = isset($claims['email']) ? (string) $claims['email'] : null;
        $profile->name = isset($claims['name']) ? (string) $claims['name'] : null;
        // tokeninfo devuelve email_verified como texto ("true"); el resto del flujo espera un booleano.
        $verified = $claims['email_verified'] ?? false;
        $profile->user = ['email_verified' => $verified === true || $verified === 'true'];

        return $profile;
    }

    /** @return list<string> El cliente web de Aether y los que emiten tokens nativos (p. ej. el de la app Android de Flowt). */
    public static function audiences(): array
    {
        $values = [(string) config('services.google.client_id'), ...(array) config('services.google.id_token_audiences', [])];

        return array_values(array_unique(array_filter(array_map('trim', $values), fn (string $value): bool => $value !== '')));
    }
}
