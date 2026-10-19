<?php

namespace Flowt\Mail\Clients;

use Flowt\Mail\Contracts\PubSubClient;
use Flowt\Mail\PubSubMessage;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class RestPubSubClient implements PubSubClient
{
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private ?string $token = null;

    private int $expiresAt = 0;

    public function pull(string $subscription, int $maxMessages = 1): array
    {
        $data = $this->request($subscription, 'pull', ['maxMessages' => max(1, min(10, $maxMessages))]);
        $received = $data['receivedMessages'] ?? [];
        if (! is_array($received)) {
            throw new RuntimeException('Pub/Sub devolvió un lote inválido.');
        }
        $messages = [];
        foreach ($received as $message) {
            if (! is_array($message) || ! is_string($message['ackId'] ?? null) || $message['ackId'] === '') {
                throw new RuntimeException('Pub/Sub devolvió un recibo inválido.');
            }
            $payload = $message['message']['data'] ?? '';
            $messages[] = new PubSubMessage($message['ackId'], is_string($payload) ? $payload : '');
        }

        return $messages;
    }

    public function acknowledge(string $subscription, string $ackId): void
    {
        $this->request($subscription, 'acknowledge', ['ackIds' => [$ackId]]);
    }

    /** @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function request(string $subscription, string $method, array $body): array
    {
        if (preg_match('#^projects/[a-zA-Z0-9._:-]+/subscriptions/[a-zA-Z0-9._~-]+$#D', $subscription) !== 1) {
            throw new RuntimeException('La suscripción Pub/Sub no tiene un formato válido.');
        }
        try {
            $url = 'https://pubsub.googleapis.com/v1/'.$subscription.':'.$method;
            $response = Http::withToken($this->accessToken())->connectTimeout(5)->timeout(30)->post($url, $body);
            if ($response->status() === 401) {
                $this->token = null;
                $response = Http::withToken($this->accessToken())->connectTimeout(5)->timeout(30)->post($url, $body);
            }
            if (! $response->successful()) {
                throw new RuntimeException('Respuesta de Pub/Sub inválida.');
            }
            if ($method === 'acknowledge') {
                return [];
            }
            if (! is_array($response->json())) {
                throw new RuntimeException('Respuesta de Pub/Sub inválida.');
            }

            return $response->json();
        } catch (Throwable) {
            // Sin excepción previa: ni respuestas del proveedor ni cabeceras entran en logs/Sentry.
            throw new RuntimeException('No se pudo completar la petición a Pub/Sub.');
        }
    }

    private function accessToken(): string
    {
        if ($this->token !== null && $this->expiresAt > now()->timestamp + 60) {
            return $this->token;
        }
        try {
            $path = (string) config('flowt.mail.pubsub_credentials');
            if ($path === '' || ! is_file($path) || ! is_readable($path)) {
                throw new RuntimeException('Credenciales no disponibles.');
            }
            // Suprimir avisos del sistema de archivos y OpenSSL; los errores se traducen abajo.
            $contents = @file_get_contents($path);
            $credentials = is_string($contents) ? json_decode($contents, true, 512, JSON_THROW_ON_ERROR) : null;
            if (! is_array($credentials) || ($credentials['type'] ?? null) !== 'service_account'
                || ! is_string($credentials['client_email'] ?? null) || ! filter_var($credentials['client_email'], FILTER_VALIDATE_EMAIL)
                || ! is_string($credentials['private_key'] ?? null)) {
                throw new RuntimeException('Credenciales inválidas.');
            }
            $issuedAt = now()->timestamp;
            $header = $this->base64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
            $claims = $this->base64Url(json_encode([
                'iss' => $credentials['client_email'], 'scope' => 'https://www.googleapis.com/auth/pubsub',
                'aud' => self::TOKEN_URL, 'iat' => $issuedAt, 'exp' => $issuedAt + 3600,
            ], JSON_THROW_ON_ERROR));
            $unsigned = $header.'.'.$claims;
            $signature = '';
            $key = @openssl_pkey_get_private($credentials['private_key']);
            $details = $key === false ? false : openssl_pkey_get_details($key);
            if ($key === false || $details === false || $details['type'] !== OPENSSL_KEYTYPE_RSA
                || ! @openssl_sign($unsigned, $signature, $key, OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('No se pudo firmar la solicitud.');
            }
            // El destino es fijo: no confiar en token_uri procedente del archivo de credenciales.
            $response = Http::asForm()->connectTimeout(5)->timeout(30)->post(self::TOKEN_URL, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $unsigned.'.'.$this->base64Url($signature),
            ]);
            $data = $response->json();
            if (! $response->successful() || ! is_array($data) || ! is_string($data['access_token'] ?? null)
                || $data['access_token'] === '' || ! is_numeric($data['expires_in'] ?? null) || (int) $data['expires_in'] <= 60) {
                throw new RuntimeException('Respuesta OAuth inválida.');
            }
            $this->token = $data['access_token'];
            $this->expiresAt = $issuedAt + min(3600, (int) $data['expires_in']);

            return $this->token;
        } catch (Throwable) {
            throw new RuntimeException('No se pudo autenticar la cuenta de servicio de Pub/Sub.');
        }
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
