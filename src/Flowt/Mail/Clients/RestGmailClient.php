<?php

namespace Flowt\Mail\Clients;

use Carbon\CarbonImmutable;
use Flowt\Mail\Contracts\GmailClient;
use Flowt\Mail\Exceptions\GmailAccessRevoked;
use Flowt\Mail\GmailMessage;
use Flowt\Mail\Models\MailConnection;
use Flowt\Mail\SanitizeBankEmail;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;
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
        $address = self::senderAddress($sender);
        $domain = $address !== null ? substr($address, (int) strpos($address, '@') + 1) : '';
        $authenticated = self::passesDmarc($authentication, strtolower($domain));

        return new GmailMessage(
            $messageId, isset($data['threadId']) ? (string) $data['threadId'] : null,
            mb_substr($sender, 0, 500), mb_substr($headers['subject'] ?? '', 0, 1000),
            CarbonImmutable::createFromTimestampUTC(intdiv((int) $data['internalDate'], 1000)),
            mb_substr($this->body($data['payload']), 0, 100_000), $authenticated,
        );
    }

    private static function passesDmarc(string $authentication, string $domain): bool
    {
        // Los comentarios pueden anidarse. Los valores entre comillas pueden contener punto y coma.
        $pattern = <<<'REGEX'
        ~(\((?:[^()\\]++|\\.|(?1))*\))|"(?:[^"\\]++|\\.)*"~s
        REGEX;
        $results = preg_replace_callback($pattern, fn (array $match): string => $match[0][0] === '(' ? ' ' : '#', $authentication);
        if ($results === null || strpbrk($results, '()"') !== false) {
            return false;
        }

        $clauses = explode(';', $results);
        if (strcasecmp(trim((string) array_shift($clauses)), 'mx.google.com') !== 0) {
            return false;
        }

        foreach ($clauses as $clause) {
            if (preg_match('/^\s*dmarc=pass\s+.*?(?<!\S)header\.from=([a-z0-9.-]+)(?=\s|$)/is', $clause, $match) === 1
                && self::alignedDomain($domain, strtolower($match[1]))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Alineación relajada de DMARC: Gmail anota en header.from el dominio que validó, que puede ser
     * el dominio principal del remitente (notifica.unicaja.es → unicaja.es). Se acepta el mismo
     * dominio o un subdominio suyo; nunca un dominio de un solo nivel ni uno distinto.
     */
    private static function alignedDomain(string $sender, string $verified): bool
    {
        if ($sender === '' || ! str_contains(trim($verified, '.'), '.') || $verified !== trim($verified, '.')) {
            return false;
        }

        return $sender === $verified || str_ends_with($sender, '.'.$verified);
    }

    public function watch(MailConnection $connection, string $topic): array
    {
        if (preg_match('#^projects/[a-zA-Z0-9._:-]+/topics/[a-zA-Z0-9._~-]+$#D', $topic) !== 1) {
            throw new RuntimeException('El tema de Gmail no tiene un formato válido.');
        }
        $data = $this->post($connection, '/watch', [
            'topicName' => $topic, 'labelIds' => ['INBOX'], 'labelFilterBehavior' => 'include',
        ]);
        $historyId = $data['historyId'] ?? null;
        $expiration = $data['expiration'] ?? null;
        if ((! is_string($historyId) && ! is_int($historyId)) || ! ctype_digit((string) $historyId)
            || (! is_string($expiration) && ! is_int($expiration)) || ! ctype_digit((string) $expiration)
            || strlen((string) $expiration) > 15 || intdiv((int) $expiration, 1000) <= now()->timestamp) {
            throw new RuntimeException('Gmail devolvió una vigilancia incompleta.');
        }

        return ['history_id' => (string) $historyId, 'expires_at' => intdiv((int) $expiration, 1000)];
    }

    public function stop(MailConnection $connection): void
    {
        $this->post($connection, '/stop');
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function post(MailConnection $connection, string $path, array $data = []): array
    {
        // Tampoco propagar excepciones de transporte: pueden contener cabeceras o tokens.
        try {
            $send = function (bool $refresh = false) use ($connection, $path, $data): Response {
                $request = Http::withToken($this->accessToken($connection, $refresh))->connectTimeout(5)->timeout(30);

                return $path === '/stop'
                    ? $request->withBody('', 'application/json')->post(self::API.$path)
                    : $request->post(self::API.$path, $data);
            };
            $response = $send();
            if ($response->status() === 401) {
                $response = $send(true);
            }
            if (! $response->successful()) {
                throw new RuntimeException('No se pudo actualizar la vigilancia de Gmail.');
            }

            // users.stop responde sin cuerpo.
            return $path === '/stop' ? [] : $this->json($response);
        } catch (Throwable) {
            throw new RuntimeException('No se pudo actualizar la vigilancia de Gmail.');
        }
    }

    /**
     * Extrae la dirección única del encabezado From (la del último <...> o la cadena entera si es válida).
     * Devuelve null si el encabezado contiene más de una dirección o no se puede analizar.
     */
    public static function senderAddress(string $from): ?string
    {
        $from = trim($from);
        if ($from === '' || preg_match('/[\r\n\p{Cc}\p{Cf}]/u', $from) === 1) {
            return null;
        }
        if (str_contains($from, '<') || str_contains($from, '>')) {
            if (preg_match('/^(.*)<([^<>]+)>$/D', $from, $match) !== 1) {
                return null;
            }
            $prefix = trim($match[1]);
            if (preg_match('/[<>@]/', $prefix) === 1
                || preg_match('/[,;]/', (string) preg_replace('/"(?:\\\\.|[^"\\\\])*"/', '', $prefix)) === 1) {
                return null;
            }
            $address = trim($match[2]);
        } else {
            $address = $from;
        }
        if (strlen($address) > 254
            || filter_var($address, FILTER_VALIDATE_EMAIL) === false
            || preg_match('/^[a-zA-Z0-9.!#$%&\x27*+\/=?^_`{|}~-]+@[a-zA-Z0-9.-]+$/D', $address) !== 1) {
            return null;
        }

        return strtolower($address);
    }

    /** @param array<string, mixed> $payload */
    private function body(array $payload): string
    {
        $plain = [];
        $html = [];
        $this->collectBody($payload, $plain, $html);

        // Como el lector de Flowt: el texto plano si lo hay; si no, el texto visible del HTML separado por espacios.
        return $plain !== [] ? implode("\n", $plain) : SanitizeBankEmail::htmlToText(implode("\n", $html));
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
        // null: Google rechazó la renovación y la conexión se guardó desconectada (fuera de la transacción se avisa).
        $token = DB::transaction(function () use ($connection, $refresh): ?string {
            $current = MailConnection::query()->whereKey($connection->id)->lockForUpdate()->firstOrFail();
            $token = $current->token;
            if ($current->status !== 'active' || $token === null) {
                throw new RuntimeException('Gmail está desconectado.');
            }
            if (strcasecmp($current->gmail_account, $connection->gmail_account) !== 0) {
                throw new RuntimeException('La cuenta Gmail ha cambiado.');
            }
            if ($refresh || $token['expires_at'] <= now()->timestamp + 60) {
                $response = Http::asForm()->timeout(30)->post('https://oauth2.googleapis.com/token', [
                    'client_id' => config('services.google.client_id'), 'client_secret' => config('services.google.client_secret'),
                    'refresh_token' => $token['refresh_token'], 'grant_type' => 'refresh_token',
                ]);
                if ($response->status() === 400 && $response->json('error') === 'invalid_grant') {
                    // Sin esto el sondeo fallaría en silencio cada cinco minutos y la app seguiría mostrando «conectado».
                    $current->update(['status' => 'disconnected', 'token' => null, 'watch_history_id' => null, 'watch_expires_at' => null]);

                    return null;
                }
                $data = $this->json($response);
                if (! is_string($data['access_token'] ?? null) || $data['access_token'] === '') {
                    throw new RuntimeException('No se pudo renovar la conexión de Gmail.');
                }
                $token['access_token'] = $data['access_token'];
                $token['expires_at'] = now()->timestamp + (int) ($data['expires_in'] ?? 3600);
                $current->update(['token' => $token]);
            }

            return $token['access_token'];
        });
        if ($token === null) {
            Log::warning('Google retiró el acceso a Gmail; la conexión queda desconectada hasta que se vuelva a conectar.', ['connection_id' => $connection->id]);

            throw new GmailAccessRevoked;
        }

        return $token;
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
