<?php

namespace Platform\Mcp\OAuth;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Platform\Mcp\McpScopes;

/**
 * Servidor de autorización OAuth 2.1 de los servidores MCP, igual que el del Worker de Flowt: el cliente se registra
 * solo (RFC 7591), manda al usuario a la pantalla de consentimiento de la aplicación y cambia el código por tokens,
 * sin copiar ningún secreto a mano. Metadatos RFC 8414 y RFC 9728, PKCE S256, indicadores de recurso (RFC 8707),
 * tokens de renovación rotatorios y revocación (RFC 7009). Cada conexión es de una sola aplicación.
 *
 * Los tokens de acceso son tokens personales de Sanctum con los permisos de la conexión, así que /mcp/{app} los acepta
 * con la misma comprobación que los tokens personales.
 */
class AuthorizationServer
{
    public const TOKEN_PREFIX = 'oauth:';

    private const ACCESS_TTL = 3600;

    private const REFRESH_DAYS = 90;

    private const CODE_MINUTES = 5;

    private const UNUSED_CLIENT_DAYS = 30;

    /** Un cliente que repite una renovación tras perder la respuesta no debe perder su conexión. */
    private const REFRESH_GRACE = 60;

    private const LOOPBACK = ['localhost', '127.0.0.1', '[::1]', '::1'];

    private const BLOCKED_SCHEMES = ['javascript', 'data', 'vbscript', 'file', 'blob', 'about', 'ftp', 'ws', 'wss'];

    public function issuer(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    public function resource(string $application): string
    {
        return $this->issuer().'/mcp/'.$application;
    }

    /** @return list<string> */
    private function scopes(?string $application = null): array
    {
        $applications = $application === null ? McpScopes::APPLICATIONS : [$application];
        $scopes = [];
        foreach ($applications as $item) {
            $scopes[] = McpScopes::read($item);
            $scopes[] = McpScopes::write($item);
        }

        return $scopes;
    }

    // --- Descubrimiento ----------------------------------------------------

    /** @return array<string, mixed> */
    public function resourceMetadata(string $application): array
    {
        return ['resource' => $this->resource($application), 'authorization_servers' => [$this->issuer()],
            'scopes_supported' => $this->scopes($application), 'bearer_methods_supported' => ['header'], 'resource_name' => ucfirst($application)];
    }

    /** @return array<string, mixed> */
    public function metadata(): array
    {
        $issuer = $this->issuer();

        return ['issuer' => $issuer, 'authorization_endpoint' => $issuer.'/oauth/authorize', 'token_endpoint' => $issuer.'/oauth/token',
            'registration_endpoint' => $issuer.'/oauth/register', 'revocation_endpoint' => $issuer.'/oauth/revoke',
            'scopes_supported' => $this->scopes(), 'response_types_supported' => ['code'], 'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'], 'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'], 'revocation_endpoint_auth_methods_supported' => ['none'],
            'authorization_response_iss_parameter_supported' => true];
    }

    /** WWW-Authenticate de un 401 en /mcp/{app}: el cliente MCP empieza el flujo solo. */
    public function challenge(string $application): string
    {
        return 'Bearer resource_metadata="'.$this->issuer().'/.well-known/oauth-protected-resource/mcp/'.$application.'", scope="'.implode(' ', $this->scopes($application)).'"';
    }

    // --- Registro dinámico de clientes ---------------------------------------

    /**
     * @param  array<array-key, mixed>  $payload
     * @return array<string, mixed>
     */
    public function register(array $payload): array
    {
        $redirects = $payload['redirect_uris'] ?? null;
        if (! is_array($redirects) || ! array_is_list($redirects) || count($redirects) < 1 || count($redirects) > 10
            || array_filter($redirects, fn ($uri): bool => ! self::validRedirect($uri)) !== []) {
            throw new OAuthError('invalid_redirect_uri', 'redirect_uris debe contener URL https, de loopback o de app nativa');
        }
        $grants = $payload['grant_types'] ?? ['authorization_code', 'refresh_token'];
        $responses = $payload['response_types'] ?? ['code'];
        if (! is_array($grants) || ! in_array('authorization_code', $grants, true) || array_diff($grants, ['authorization_code', 'refresh_token']) !== []
            || $responses !== ['code']) {
            throw new OAuthError('invalid_client_metadata', 'Solo se admite el flujo authorization_code con PKCE');
        }
        $name = is_string($payload['client_name'] ?? null) ? mb_substr(trim((string) preg_replace('/[\x00-\x1f\x7f-\x9f<>]/u', '', $payload['client_name'])), 0, 80) : '';
        $clientId = 'aether-'.self::random(18);
        $redirects = array_values(array_unique($redirects));
        DB::table('mcp_oauth_clients')->insert(['id' => $clientId, 'client_name' => $name !== '' ? $name : 'Cliente MCP',
            'redirect_uris' => json_encode($redirects, JSON_THROW_ON_ERROR), 'expires_at' => now()->addDays(self::UNUSED_CLIENT_DAYS), 'created_at' => now()]);

        // Todos los clientes son públicos: PKCE protege el código y no se emite secreto aunque se pida.
        return ['client_id' => $clientId, 'client_id_issued_at' => now()->getTimestamp(), 'client_name' => $name !== '' ? $name : 'Cliente MCP',
            'redirect_uris' => $redirects, 'token_endpoint_auth_method' => 'none', 'grant_types' => array_values($grants), 'response_types' => ['code']];
    }

    /** @return array{client_name: string, redirect_uris: list<string>}|null */
    private function client(mixed $clientId): ?array
    {
        if (! is_string($clientId) || preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $clientId) !== 1) {
            return null;
        }
        $row = DB::table('mcp_oauth_clients')->where('id', $clientId)->first();

        return $row === null ? null : ['client_name' => (string) $row->client_name, 'redirect_uris' => json_decode((string) $row->redirect_uris, true)];
    }

    // --- Petición de autorización ---------------------------------------------

    /**
     * Aplicación de la petición: por el recurso pedido o, sin él, por los permisos. Null si no se sabe.
     *
     * @param  array<array-key, mixed>  $params
     */
    public function applicationFor(array $params): ?string
    {
        $resource = $params['resource'] ?? null;
        if (is_string($resource) && $resource !== '') {
            foreach (McpScopes::APPLICATIONS as $application) {
                if (rtrim($resource, '/') === $this->resource($application)) {
                    return $application;
                }
            }

            return null;
        }
        $found = [];
        foreach (preg_split('/\s+/', is_string($params['scope'] ?? null) ? $params['scope'] : '') ?: [] as $scope) {
            foreach (McpScopes::APPLICATIONS as $application) {
                if (in_array($scope, $this->scopes($application), true)) {
                    $found[$application] = true;
                }
            }
        }

        return count($found) === 1 ? (string) array_key_first($found) : null;
    }

    /**
     * Valida la petición tal y como la recibe la pantalla de consentimiento.
     *
     * @return array{application: string, client_id: string, client_name: string, redirect_uri: string, state: string|null, code_challenge: string, scopes: list<string>}
     */
    private function request(mixed $params): array
    {
        if (! is_array($params) || array_filter($params, fn ($value): bool => ! is_string($value)) !== []) {
            throw new OAuthError('invalid_request', 'Petición de autorización no válida');
        }
        $client = $this->client($params['client_id'] ?? null);
        if ($client === null) {
            throw new OAuthError('invalid_client', 'Esta aplicación no está registrada. Vuelve a conectarla desde el principio.');
        }
        $redirect = ($params['redirect_uri'] ?? '') !== '' ? $params['redirect_uri'] : (count($client['redirect_uris']) === 1 ? $client['redirect_uris'][0] : null);
        if (! is_string($redirect) || ! self::validRedirect($redirect)
            || array_filter($client['redirect_uris'], fn (string $registered): bool => self::sameRedirect($redirect, $registered)) === []) {
            throw new OAuthError('invalid_request', 'La dirección de retorno no coincide con la registrada por la aplicación.');
        }
        $state = $params['state'] ?? null;
        if ($state !== null && strlen($state) > 2000) {
            $this->reject($redirect, null, 'invalid_request', 'state demasiado largo');
        }
        if (($params['response_type'] ?? null) !== 'code') {
            $this->reject($redirect, $state, 'unsupported_response_type', 'Solo se admite response_type=code');
        }
        $challenge = $params['code_challenge'] ?? '';
        if (($params['code_challenge_method'] ?? null) !== 'S256' || preg_match('/^[A-Za-z0-9_-]{43,128}$/D', $challenge) !== 1) {
            $this->reject($redirect, $state, 'invalid_request', 'Se requiere PKCE con S256');
        }
        $application = $this->applicationFor($params);
        if ($application === null) {
            $this->reject($redirect, $state, 'invalid_target', 'El recurso solicitado no es un servidor MCP de Aether');
        }
        $allowed = $this->scopes($application);
        $requested = array_values(array_intersect(preg_split('/\s+/', $params['scope'] ?? '') ?: [], $allowed));

        return ['application' => $application, 'client_id' => $params['client_id'], 'client_name' => $client['client_name'], 'redirect_uri' => $redirect,
            'state' => $state, 'code_challenge' => $challenge, 'scopes' => $requested !== [] ? array_values(array_unique($requested)) : $allowed];
    }

    private function reject(string $redirect, ?string $state, string $error, string $description): never
    {
        throw new OAuthError($error, $description, 400, self::withQuery($redirect, ['error' => $error, 'error_description' => $description, 'state' => $state, 'iss' => $this->issuer()]));
    }

    /** @return array<string, mixed> */
    public function describe(mixed $params): array
    {
        $request = $this->request($params);
        $host = parse_url($request['redirect_uri'], PHP_URL_HOST);
        $scheme = parse_url($request['redirect_uri'], PHP_URL_SCHEME);

        return ['application' => $request['application'], 'client_name' => $request['client_name'], 'scopes' => $request['scopes'],
            'redirect_host' => is_string($host) && $host !== '' ? $host : $scheme.':', 'local' => in_array($host, self::LOOPBACK, true)];
    }

    /** La respuesta del usuario con sesión iniciada. Devuelve la URL que le lleva de vuelta al cliente. */
    public function decide(User $user, mixed $params, bool $approve, bool $write = true): string
    {
        $request = $this->request($params);
        $back = ['state' => $request['state'], 'iss' => $this->issuer()];
        if (! $approve) {
            return self::withQuery($request['redirect_uri'], ['error' => 'access_denied', ...$back]);
        }
        $application = $request['application'];
        $scopes = array_values(array_filter($request['scopes'], fn (string $scope): bool => $scope !== McpScopes::write($application) || $write));
        if (! in_array(McpScopes::read($application), $scopes, true)) {
            array_unshift($scopes, McpScopes::read($application));
        }
        $code = 'aether_ac_'.self::random();
        DB::table('mcp_oauth_codes')->insert(['digest' => hash('sha256', $code), 'user_id' => $user->id, 'client_id' => $request['client_id'],
            'application' => $application, 'client_name' => $request['client_name'], 'redirect_uri' => $request['redirect_uri'],
            'code_challenge' => $request['code_challenge'], 'scopes' => json_encode($scopes, JSON_THROW_ON_ERROR), 'used' => false,
            'expires_at' => now()->addMinutes(self::CODE_MINUTES), 'created_at' => now()]);

        return self::withQuery($request['redirect_uri'], ['code' => $code, ...$back]);
    }

    // --- Endpoint de tokens ----------------------------------------------------

    /**
     * @param  array<array-key, mixed>  $form
     * @return array<string, mixed>
     */
    public function token(array $form): array
    {
        $clientId = $form['client_id'] ?? null;
        if (! is_string($clientId) || $this->client($clientId) === null) {
            throw new OAuthError('invalid_client', 'Cliente desconocido', 401);
        }
        $grant = $form['grant_type'] ?? null;
        if (! in_array($grant, ['authorization_code', 'refresh_token'], true)) {
            throw new OAuthError('unsupported_grant_type', 'Solo authorization_code y refresh_token');
        }
        // Los rechazos se devuelven, no se lanzan, para que se confirme la limpieza que deciden.
        $result = DB::transaction(fn (): array|OAuthError => $grant === 'authorization_code' ? $this->redeem($clientId, $form) : $this->refresh($clientId, $form));
        if ($result instanceof OAuthError) {
            throw $result;
        }
        $this->prune();

        return $result;
    }

    /** @param array<array-key, mixed> $form */
    private function redeem(string $clientId, array $form): array|OAuthError
    {
        $invalid = new OAuthError('invalid_grant', 'Código de autorización no válido o caducado');
        $code = $form['code'] ?? null;
        $verifier = $form['code_verifier'] ?? null;
        if (! is_string($code) || ! is_string($verifier) || preg_match('/^[A-Za-z0-9._~-]{43,128}$/D', $verifier) !== 1) {
            return $invalid;
        }
        $stored = DB::table('mcp_oauth_codes')->where('digest', hash('sha256', $code))->lockForUpdate()->first();
        if ($stored === null || $stored->client_id !== $clientId) {
            return $invalid;
        }
        if ((bool) $stored->used) {
            // Un código presentado dos veces probablemente fue interceptado: se retira todo lo que produjo.
            if ($stored->grant_id !== null) {
                $this->end((string) $stored->grant_id);
            }

            return $invalid;
        }
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $redirect = $form['redirect_uri'] ?? null;
        if (Carbon::parse($stored->expires_at)->lte(now()) || ! hash_equals((string) $stored->code_challenge, $challenge)
            || ($redirect !== null && $redirect !== $stored->redirect_uri)) {
            return $invalid;
        }
        $application = (string) $stored->application;
        $resource = $form['resource'] ?? null;
        if ($resource !== null && (! is_string($resource) || rtrim($resource, '/') !== $this->resource($application))) {
            return new OAuthError('invalid_target', 'El recurso solicitado no es este servidor');
        }
        $grantId = self::random(18);
        $host = parse_url((string) $stored->redirect_uri, PHP_URL_HOST);
        DB::table('mcp_oauth_grants')->insert(['id' => $grantId, 'user_id' => $stored->user_id, 'client_id' => $clientId, 'application' => $application,
            'client_name' => $stored->client_name, 'scopes' => $stored->scopes, 'redirect_host' => is_string($host) && $host !== '' ? $host : null,
            'last_used_at' => now(), 'created_at' => now()]);
        DB::table('mcp_oauth_codes')->where('digest', $stored->digest)->update(['used' => true, 'grant_id' => $grantId]);
        DB::table('mcp_oauth_clients')->where('id', $clientId)->update(['expires_at' => null]);

        return $this->issue((string) $stored->user_id, $clientId, $application, $grantId, json_decode((string) $stored->scopes, true));
    }

    /** @param array<array-key, mixed> $form */
    private function refresh(string $clientId, array $form): array|OAuthError
    {
        $invalid = new OAuthError('invalid_grant', 'Token de renovación no válido o caducado');
        $token = $form['refresh_token'] ?? null;
        if (! is_string($token)) {
            return $invalid;
        }
        $stored = DB::table('mcp_oauth_refresh_tokens')->where('digest', hash('sha256', $token))->lockForUpdate()->first();
        if ($stored === null || $stored->client_id !== $clientId || Carbon::parse($stored->expires_at)->lte(now())) {
            return $invalid;
        }
        $grant = DB::table('mcp_oauth_grants')->where('id', $stored->grant_id)->lockForUpdate()->first();
        if ($grant === null) {
            return $invalid;
        }
        if ($stored->rotated_at !== null && Carbon::parse($stored->rotated_at)->addSeconds(self::REFRESH_GRACE)->lt(now())) {
            // Un token antiguo mucho después de rotar indica una fuga: se termina la conexión.
            $this->end((string) $grant->id);

            return $invalid;
        }
        $scopes = json_decode((string) $stored->scopes, true);
        if (is_string($form['scope'] ?? null) && $form['scope'] !== '') {
            $narrowed = array_values(array_intersect($scopes, preg_split('/\s+/', $form['scope']) ?: []));
            if ($narrowed !== []) {
                $scopes = $narrowed;
            }
        }
        if ($stored->rotated_at === null) {
            DB::table('mcp_oauth_refresh_tokens')->where('digest', $stored->digest)->update(['rotated_at' => now(), 'expires_at' => now()->addDay()]);
        }
        DB::table('mcp_oauth_grants')->where('id', $grant->id)->update(['last_used_at' => now()]);

        return $this->issue((string) $grant->user_id, $clientId, (string) $grant->application, (string) $grant->id, $scopes);
    }

    /**
     * @param  list<string>  $scopes
     * @return array<string, mixed>
     */
    private function issue(string $userId, string $clientId, string $application, string $grantId, array $scopes): array
    {
        $user = User::query()->findOrFail($userId);
        $access = $user->createToken(self::TOKEN_PREFIX.$application.':'.$grantId, $scopes, now()->addSeconds(self::ACCESS_TTL))->plainTextToken;
        $refresh = 'aether_rt_'.self::random();
        DB::table('mcp_oauth_refresh_tokens')->insert(['digest' => hash('sha256', $refresh), 'grant_id' => $grantId, 'client_id' => $clientId,
            'scopes' => json_encode($scopes, JSON_THROW_ON_ERROR), 'expires_at' => now()->addDays(self::REFRESH_DAYS), 'created_at' => now()]);

        return ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => self::ACCESS_TTL, 'refresh_token' => $refresh, 'scope' => implode(' ', $scopes)];
    }

    /** RFC 7009: revocar cualquier token de una conexión termina esa conexión. */
    public function revoke(array $form): void
    {
        $clientId = $form['client_id'] ?? null;
        if (! is_string($clientId) || $this->client($clientId) === null) {
            throw new OAuthError('invalid_client', 'Cliente desconocido', 401);
        }
        $token = $form['token'] ?? null;
        if (! is_string($token)) {
            return;
        }
        $refresh = DB::table('mcp_oauth_refresh_tokens')->where('digest', hash('sha256', $token))->first();
        if ($refresh !== null) {
            if ($refresh->client_id === $clientId) {
                $this->end((string) $refresh->grant_id);
            }

            return;
        }
        [$id] = array_pad(explode('|', $token, 2), 1, '');
        $access = ctype_digit($id) ? DB::table('personal_access_tokens')->where('id', (int) $id)->where('name', 'like', self::TOKEN_PREFIX.'%')->first() : null;
        if ($access !== null && hash_equals((string) $access->token, hash('sha256', explode('|', $token, 2)[1] ?? ''))) {
            $grantId = explode(':', (string) $access->name, 3)[2] ?? '';
            $grant = DB::table('mcp_oauth_grants')->where('id', $grantId)->first();
            if ($grant !== null && $grant->client_id === $clientId) {
                $this->end($grantId);
            }
        }
    }

    private function end(string $grantId): void
    {
        $grant = DB::table('mcp_oauth_grants')->where('id', $grantId)->first();
        if ($grant === null) {
            return;
        }
        DB::table('personal_access_tokens')->where('name', self::TOKEN_PREFIX.$grant->application.':'.$grantId)->delete();
        DB::table('mcp_oauth_refresh_tokens')->where('grant_id', $grantId)->delete();
        DB::table('mcp_oauth_grants')->where('id', $grantId)->delete();
    }

    /** Borra códigos y tokens de renovación caducados y clientes que nunca se conectaron. */
    public function prune(): void
    {
        DB::table('mcp_oauth_codes')->where('expires_at', '<', now()->subDay())->delete();
        DB::table('mcp_oauth_refresh_tokens')->where('expires_at', '<', now())->delete();
        DB::table('mcp_oauth_clients')->whereNotNull('expires_at')->where('expires_at', '<', now())->delete();
    }

    // --- Conexiones del usuario (pantalla de ajustes) -------------------------

    /** @return list<array<string, mixed>> */
    public function connections(User $user, ?string $application = null): array
    {
        return DB::table('mcp_oauth_grants')->where('user_id', $user->id)->when($application !== null, fn ($query) => $query->where('application', $application))
            ->orderByDesc('created_at')->get()->map(fn (object $grant): array => [
                'id' => $grant->id, 'application' => $grant->application, 'client_name' => $grant->client_name,
                'scopes' => json_decode((string) $grant->scopes, true), 'write' => in_array(McpScopes::write((string) $grant->application), json_decode((string) $grant->scopes, true), true),
                'redirect_host' => $grant->redirect_host,
                'created_at' => $grant->created_at === null ? null : Carbon::parse($grant->created_at)->toISOString(),
                'last_used_at' => $grant->last_used_at === null ? null : Carbon::parse($grant->last_used_at)->toISOString(),
            ])->values()->all();
    }

    public function disconnect(User $user, string $grantId): bool
    {
        if (! DB::table('mcp_oauth_grants')->where('id', $grantId)->where('user_id', $user->id)->exists()) {
            return false;
        }
        $this->end($grantId);

        return true;
    }

    // --- Utilidades ------------------------------------------------------------

    private static function random(int $bytes = 32): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    /** HTTPS, HTTP de loopback o el esquema propio de una app nativa (RFC 8252). Nunca esquemas de script. */
    public static function validRedirect(mixed $uri): bool
    {
        if (! is_string($uri) || $uri === '' || strlen($uri) > 2000 || preg_match('/[\x00-\x20#]/', $uri) === 1) {
            return false;
        }
        $parts = parse_url($uri);
        if ($parts === false || ! isset($parts['scheme']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        if (in_array($scheme, self::BLOCKED_SCHEMES, true)) {
            return false;
        }

        return match ($scheme) {
            'https' => ($parts['host'] ?? '') !== '',
            'http' => in_array(strtolower($parts['host'] ?? ''), self::LOOPBACK, true),
            default => true,
        };
    }

    /** Las apps nativas escuchan en un puerto de loopback efímero: el puerto no se compara. */
    public static function sameRedirect(string $requested, string $registered): bool
    {
        if ($requested === $registered) {
            return true;
        }
        $a = parse_url($requested);
        $b = parse_url($registered);
        if ($a === false || $b === false || ($a['scheme'] ?? '') !== 'http' || ($b['scheme'] ?? '') !== 'http') {
            return false;
        }

        $host = $a['host'] ?? '';

        return $host === ($b['host'] ?? '') && in_array($host, self::LOOPBACK, true)
            && ($a['path'] ?? '') === ($b['path'] ?? '') && ($a['query'] ?? '') === ($b['query'] ?? '');
    }

    /** @param array<string, string|null> $params */
    private static function withQuery(string $uri, array $params): string
    {
        $query = http_build_query(array_filter($params, fn (?string $value): bool => $value !== null), '', '&', PHP_QUERY_RFC3986);

        return $uri.(str_contains($uri, '?') ? '&' : '?').$query;
    }
}
