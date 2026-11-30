<?php

namespace Platform\Notifications\Clients;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Envío de avisos por FCM HTTP v1 con la cuenta de servicio del proyecto de Firebase de la app
 * (FCM_CREDENTIALS apunta a su JSON). Sin credenciales no se envía nada.
 */
class FcmClient
{
    public const SENT = 'sent';

    public const DEAD = 'dead';

    public const FAILED = 'failed';

    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    /** @return array{project_id: string, client_email: string, private_key: string, token_uri: string}|null */
    public function credentials(): ?array
    {
        $path = (string) config('services.fcm.credentials');
        if ($path === '' || ! is_file($path) || ! is_readable($path)) {
            return null;
        }
        $json = json_decode((string) file_get_contents($path), true);
        if (! is_array($json)) {
            return null;
        }
        foreach (['project_id', 'client_email', 'private_key'] as $key) {
            if (! is_string($json[$key] ?? null) || $json[$key] === '') {
                return null;
            }
        }

        return [
            'project_id' => $json['project_id'], 'client_email' => $json['client_email'], 'private_key' => $json['private_key'],
            'token_uri' => is_string($json['token_uri'] ?? null) ? $json['token_uri'] : 'https://oauth2.googleapis.com/token',
        ];
    }

    public function configured(): bool
    {
        return $this->credentials() !== null;
    }

    /**
     * @param  array<string, string>  $data
     * @return self::SENT|self::DEAD|self::FAILED
     */
    public function send(string $token, string $title, string $body, ?string $channelId = null, array $data = [], bool $private = true): string
    {
        $credentials = $this->credentials() ?? throw new RuntimeException('FCM no está configurado.');
        $message = ['token' => $token, 'notification' => ['title' => $title, 'body' => $body],
            'android' => ['priority' => 'high', 'notification' => array_filter([
                'channel_id' => $channelId,
                // En la pantalla de bloqueo, sin el texto del aviso.
                'visibility' => $private ? 'PRIVATE' : null,
            ])]];
        if ($data !== []) {
            $message['data'] = $data;
        }

        $response = Http::timeout(10)->withToken($this->accessToken($credentials))
            ->post('https://fcm.googleapis.com/v1/projects/'.rawurlencode($credentials['project_id']).'/messages:send', ['message' => $message]);
        if ($response->successful()) {
            return self::SENT;
        }

        $error = (array) $response->json('error', []);
        $codes = array_map(fn ($detail): string => is_array($detail) ? (string) ($detail['errorCode'] ?? '') : '', (array) ($error['details'] ?? []));
        $text = strtolower((string) ($error['message'] ?? ''));
        if ($response->status() === 404 || in_array('UNREGISTERED', $codes, true) || in_array('SENDER_ID_MISMATCH', $codes, true)
            || (($error['status'] ?? null) === 'INVALID_ARGUMENT' && str_contains($text, 'token'))) {
            return self::DEAD;
        }

        return self::FAILED;
    }

    /** @param array{project_id: string, client_email: string, private_key: string, token_uri: string} $credentials */
    private function accessToken(array $credentials): string
    {
        return Cache::remember('fcm.access_token.'.sha1($credentials['client_email']), 3000, function () use ($credentials): string {
            $now = now()->getTimestamp();
            $segments = [
                $this->base64Url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])),
                $this->base64Url((string) json_encode(['iss' => $credentials['client_email'], 'scope' => self::SCOPE,
                    'aud' => $credentials['token_uri'], 'iat' => $now, 'exp' => $now + 3600])),
            ];
            $signature = '';
            if (! openssl_sign(implode('.', $segments), $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('No se pudo firmar la petición de acceso a FCM.');
            }
            $segments[] = $this->base64Url($signature);

            $response = Http::asForm()->timeout(10)->post($credentials['token_uri'], [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => implode('.', $segments),
            ]);
            $token = $response->json('access_token');
            if (! $response->successful() || ! is_string($token) || $token === '') {
                throw new RuntimeException('Google no ha dado acceso a FCM.');
            }

            return $token;
        });
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
