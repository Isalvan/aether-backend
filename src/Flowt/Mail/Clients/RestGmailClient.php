<?php

namespace Flowt\Mail\Clients;

use Carbon\CarbonImmutable;
use Flowt\Mail\Contracts\GmailClient;
use Flowt\Mail\GmailMessage;
use Flowt\Mail\Models\MailConnection;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use ValueError;

class RestGmailClient implements GmailClient
{
    public const SCOPE = 'https://www.googleapis.com/auth/gmail.readonly';

    private const API = 'https://gmail.googleapis.com/gmail/v1/users/me';

    public function authorizationUrl(string $state): string
    {
        if (blank(config('services.google.client_id')) || blank(config('services.google.client_secret'))) {
            throw new RuntimeException('Google no está configurado.');
        }

        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => config('services.google.client_id'), 'redirect_uri' => config('flowt.mail.redirect_uri'),
            'response_type' => 'code', 'scope' => self::SCOPE, 'access_type' => 'offline',
            'prompt' => 'consent', 'include_granted_scopes' => 'false', 'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function exchangeCode(string $code): array
    {
        $response = Http::asForm()->timeout(30)->post('https://oauth2.googleapis.com/token', [
            'client_id' => config('services.google.client_id'), 'client_secret' => config('services.google.client_secret'),
            'redirect_uri' => config('flowt.mail.redirect_uri'), 'code' => $code, 'grant_type' => 'authorization_code',
        ]);
        $data = $this->json($response);
        $scopes = explode(' ', (string) ($data['scope'] ?? ''));
        $otherGmailScopes = array_filter($scopes, fn (string $scope): bool => $scope === 'https://mail.google.com/'
            || (str_starts_with($scope, 'https://www.googleapis.com/auth/gmail.') && $scope !== self::SCOPE));
        if (! in_array(self::SCOPE, $scopes, true) || $otherGmailScopes !== []) {
            throw new RuntimeException('Google no concedió acceso de solo lectura.');
        }
        if (! is_string($data['access_token'] ?? null) || ! is_string($data['refresh_token'] ?? null)
            || $data['access_token'] === '' || $data['refresh_token'] === '') {
            throw new RuntimeException('Google no entregó un token renovable. Vuelve a conectar Gmail.');
        }
        $profile = $this->json(Http::withToken($data['access_token'])->timeout(30)->get(self::API.'/profile'));
        if (! is_string($profile['emailAddress'] ?? null) || ! filter_var($profile['emailAddress'], FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('No se pudo identificar la cuenta de Gmail.');
        }

        return [
            'account' => $profile['emailAddress'],
            'token' => ['access_token' => $data['access_token'], 'refresh_token' => $data['refresh_token'], 'expires_at' => now()->timestamp + (int) ($data['expires_in'] ?? 3600)],
            'history_id' => isset($profile['historyId']) ? (string) $profile['historyId'] : null,
        ];
    }

    public function listMessageIds(MailConnection $connection, array $senders): array
    {
        if ($senders === []) {
            return [];
        }
        // Solapar un día para retrasos de indexación, sin importar avisos anteriores a la conexión.
        $floor = $connection->read_from_at->timestamp ?? $connection->created_at->timestamp ?? now()->timestamp;
        $since = max($floor, ($connection->last_read_at->timestamp ?? $floor) - 86400) - 1;
        $query = '{'.implode(' ', array_map(fn (string $sender): string => 'from:'.$sender, $senders)).'} after:'.$since;
        $ids = [];
        $page = null;
        $seenPages = [];
        do {
            $data = $this->get($connection, '/messages', array_filter(['q' => $query, 'maxResults' => 500, 'pageToken' => $page]));
            foreach ($data['messages'] ?? [] as $message) {
                if (is_string($message['id'] ?? null) && preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $message['id']) === 1) {
                    $ids[] = $message['id'];
                }
            }
            $page = $data['nextPageToken'] ?? null;
            if ($page !== null) {
                if (! is_string($page) || isset($seenPages[$page])) {
                    throw new RuntimeException('Gmail devolvió una paginación inválida.');
                }
                $seenPages[$page] = true;
            }
        } while ($page !== null);

        return array_values(array_unique($ids));
    }

    public function readMessage(MailConnection $connection, string $messageId): GmailMessage
    {
        $data = $this->get($connection, '/messages/'.rawurlencode($messageId), ['format' => 'full']);
        if (($data['id'] ?? null) !== $messageId || ! isset($data['internalDate'], $data['payload']) || ! is_array($data['payload'])) {
            throw new RuntimeException('Gmail devolvió un mensaje incompleto.');
        }
        $headers = [];
        foreach ($data['payload']['headers'] ?? [] as $header) {
            // Conservar el primero: Google antepone su Authentication-Results al recibido del emisor.
            $name = strtolower((string) ($header['name'] ?? ''));
            $headers[$name] ??= mb_decode_mimeheader((string) ($header['value'] ?? ''));
        }
        $sender = $headers['from'] ?? '';
        $authentication = $headers['authentication-results'] ?? '';
        $domain = preg_match('/@([a-z0-9.-]+)\b/i', $sender, $matches) === 1 ? strtolower($matches[1]) : '';
        $authenticated = str_starts_with(strtolower(ltrim($authentication)), 'mx.google.com;')
            && preg_match('/\bdmarc=pass\b/i', $authentication) === 1
            && $domain !== ''
            && preg_match('/\bheader\.from='.preg_quote($domain, '/').'(?:[;\s]|$)/i', $authentication) === 1;

        return new GmailMessage(
            $messageId, isset($data['threadId']) ? (string) $data['threadId'] : null,
            mb_substr($sender, 0, 500), mb_substr($headers['subject'] ?? '', 0, 1000),
            CarbonImmutable::createFromTimestampUTC(intdiv((int) $data['internalDate'], 1000)),
            mb_substr($this->body($data['payload']), 0, 100_000), $authenticated,
        );
    }

    /** @param array<string, mixed> $payload */
    private function body(array $payload): string
    {
        $plain = [];
        $html = [];
        $this->collectBody($payload, $plain, $html);

        return $plain !== [] ? implode("\n", $plain) : html_entity_decode(strip_tags(implode("\n", $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** @param array<string, mixed> $part
     * @param  list<string>  $plain
     * @param  list<string>  $html
     */
    private function collectBody(array $part, array &$plain, array &$html): void
    {
        // Los adjuntos no son evidencia para el parser; solo cuerpos MIME sin nombre de archivo.
        if (($part['filename'] ?? '') !== '') {
            return;
        }
        if (is_string($part['body']['data'] ?? null)) {
            $decoded = base64_decode(strtr($part['body']['data'], '-_', '+/'), true);
            if ($decoded !== false) {
                $charset = 'UTF-8';
                foreach ($part['headers'] ?? [] as $header) {
                    if (strtolower((string) ($header['name'] ?? '')) === 'content-type'
                        && preg_match('/charset=["\x27]?([a-zA-Z0-9._-]+)/i', (string) ($header['value'] ?? ''), $match) === 1) {
                        $charset = $match[1];
                    }
                }
                try {
                    $decoded = (string) mb_convert_encoding($decoded, 'UTF-8', $charset);
                } catch (ValueError $exception) {
                    $decoded = (string) mb_convert_encoding($decoded, 'UTF-8', 'UTF-8');
                }
                if (($part['mimeType'] ?? '') === 'text/plain') {
                    $plain[] = $decoded;
                } elseif (($part['mimeType'] ?? '') === 'text/html') {
                    $html[] = $decoded;
                }
            }
        }
        foreach ($part['parts'] ?? [] as $child) {
            if (is_array($child)) {
                $this->collectBody($child, $plain, $html);
            }
        }
    }

    /** @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private function get(MailConnection $connection, string $path, array $query = []): array
    {
        $response = Http::withToken($this->accessToken($connection))->timeout(30)->get(self::API.$path, $query);
        if ($response->status() === 401) {
            $response = Http::withToken($this->accessToken($connection, true))->timeout(30)->get(self::API.$path, $query);
        }

        return $this->json($response);
    }

    private function accessToken(MailConnection $connection, bool $refresh = false): string
    {
        return DB::transaction(function () use ($connection, $refresh): string {
            $current = MailConnection::query()->whereKey($connection->id)->lockForUpdate()->firstOrFail();
            $token = $current->token;
            if ($current->status !== 'active' || $token === null) {
                throw new RuntimeException('Gmail está desconectado.');
            }
            if (strcasecmp($current->gmail_account, $connection->gmail_account) !== 0) {
                throw new RuntimeException('La cuenta Gmail ha cambiado.');
            }
            if ($refresh || $token['expires_at'] <= now()->timestamp + 60) {
                $data = $this->json(Http::asForm()->timeout(30)->post('https://oauth2.googleapis.com/token', [
                    'client_id' => config('services.google.client_id'), 'client_secret' => config('services.google.client_secret'),
                    'refresh_token' => $token['refresh_token'], 'grant_type' => 'refresh_token',
                ]));
                if (! is_string($data['access_token'] ?? null) || $data['access_token'] === '') {
                    throw new RuntimeException('No se pudo renovar la conexión de Gmail.');
                }
                $token['access_token'] = $data['access_token'];
                $token['expires_at'] = now()->timestamp + (int) ($data['expires_in'] ?? 3600);
                $current->update(['token' => $token]);
            }

            return $token['access_token'];
        });
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        // No lanzar RequestException: incluye respuesta/URL y podría filtrar credenciales o correos.
        if (! $response->successful() || ! is_array($response->json())) {
            throw new RuntimeException('No se pudo completar la petición a Gmail.');
        }

        return $response->json();
    }
}
