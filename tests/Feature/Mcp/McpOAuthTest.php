<?php

use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Platform\Audit\Models\AuditEntry;
use Platform\Identity\Actions\ChangePassword;
use Platform\Identity\Actions\CompletePasswordReset;
use Platform\Identity\Actions\DeleteUser;
use Platform\Identity\Actions\DisableUser;
use Platform\Identity\Actions\IssuePasswordReset;
use Platform\Identity\Enums\UserStatus;
use Platform\Identity\Models\User;

uses(RefreshDatabase::class);

function oauthRedirect(): string
{
    return 'https://chatgpt.com/connector_platform_oauth_redirect';
}

function oauthVerifier(): string
{
    return 'verificador-sintetico-de-pkce-con-mas-de-cuarenta-y-tres-caracteres';
}

function oauthChallenge(): string
{
    return rtrim(strtr(base64_encode(hash('sha256', oauthVerifier(), true)), '+/', '-_'), '=');
}

function oauthSession(User $user): void
{
    Auth::forgetGuards();
    test()->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
}

/** @return array<string, string> */
function oauthParams(string $clientId, string $application = 'flowt', array $extra = []): array
{
    return ['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => oauthRedirect(), 'state' => 'estado-1',
        'code_challenge' => oauthChallenge(), 'code_challenge_method' => 'S256', 'resource' => config('app.url').'/mcp/'.$application,
        'scope' => $application.':read '.$application.':write', ...$extra];
}

function oauthClient(): string
{
    return test()->postJson('/oauth/register', ['client_name' => 'ChatGPT', 'redirect_uris' => [oauthRedirect()]])->assertCreated()->json('client_id');
}

function oauthCode(User $user, string $client, string $application = 'flowt', bool $write = true): string
{
    oauthSession($user);
    $redirect = test()->postJson('/api/v1/account/mcp-oauth/decision', ['params' => oauthParams($client, $application), 'approve' => true, 'write' => $write])
        ->assertOk()->json('data.redirect_to');
    parse_str((string) parse_url($redirect, PHP_URL_QUERY), $query);
    Auth::forgetGuards();

    return $query['code'];
}

/** @return array{0: string, 1: array<string, mixed>} */
function oauthConnect(User $user, string $application = 'flowt', bool $write = true): array
{
    $client = oauthClient();
    $code = oauthCode($user, $client, $application, $write);
    $tokens = test()->post('/oauth/token', ['grant_type' => 'authorization_code', 'client_id' => $client, 'code' => $code,
        'code_verifier' => oauthVerifier(), 'redirect_uri' => oauthRedirect()])->assertOk()->json();

    return [$client, [...$tokens, 'code' => $code]];
}

it('anuncia los metadatos y responde 401 con el desafío para que el cliente se conecte solo', function () {
    $this->postJson('/mcp/flowt', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", resource_metadata="'.config('app.url').'/.well-known/oauth-protected-resource/mcp/flowt"');
    $this->getJson('/.well-known/oauth-protected-resource/mcp/zenith')->assertOk()
        ->assertJsonPath('resource', config('app.url').'/mcp/zenith')->assertJsonPath('authorization_servers.0', config('app.url'));
    $this->getJson('/.well-known/oauth-protected-resource/mcp/otra')->assertNotFound();
    $this->getJson('/.well-known/oauth-authorization-server')->assertOk()
        ->assertJsonPath('registration_endpoint', config('app.url').'/oauth/register')->assertJsonPath('code_challenge_methods_supported', ['S256']);
});

it('registra clientes públicos y rechaza retornos peligrosos', function () {
    $this->postJson('/oauth/register', ['client_name' => "<b>Chat\x01GPT</b>", 'redirect_uris' => [oauthRedirect(), 'http://127.0.0.1:3000/cb', 'cursor://callback']])
        ->assertCreated()->assertJsonPath('client_name', 'bChatGPT/b')->assertJsonPath('token_endpoint_auth_method', 'none');
    foreach (['http://ejemplo.com/cb', 'javascript:alert(1)', 'https://user:pass@ejemplo.com/cb', 'https://ejemplo.com/cb#x'] as $uri) {
        $this->postJson('/oauth/register', ['redirect_uris' => [$uri]])->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
    }
    $this->postJson('/oauth/register', ['redirect_uris' => [oauthRedirect()], 'response_types' => ['token']])->assertStatus(400)->assertJsonPath('error', 'invalid_client_metadata');
});

it('devuelve invalid_client_metadata si grant_types contiene un valor que no es una cadena', function () {
    $this->postJson('/oauth/register', ['redirect_uris' => [oauthRedirect()], 'grant_types' => ['authorization_code', ['refresh_token']]])
        ->assertStatus(400)->assertJsonPath('error', 'invalid_client_metadata');
    $this->assertDatabaseCount('mcp_oauth_clients', 0);
});

it('rechaza en el registro un host de retorno de más de 253 caracteres', function () {
    $host = str_repeat(str_repeat('a', 63).'.', 3).str_repeat('b', 61);

    $this->postJson('/oauth/register', ['redirect_uris' => ['https://'.$host.'/cb']])->assertCreated();
    $this->postJson('/oauth/register', ['redirect_uris' => ['https://'.$host.'b/cb']])
        ->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
});

it('rechaza al canjear un código antiguo con un host de retorno demasiado largo', function () {
    $user = flowtUser();
    $client = oauthClient();
    $code = oauthCode($user, $client);
    $digest = hash('sha256', $code);
    // Simula un código persistido antes de validar la longitud del host.
    DB::table('mcp_oauth_codes')->where('digest', $digest)->update(['redirect_uri' => 'https://'.str_repeat('a', 256).'/cb']);

    $this->post('/oauth/token', ['grant_type' => 'authorization_code', 'client_id' => $client, 'code' => $code, 'code_verifier' => oauthVerifier()])
        ->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
    $this->assertDatabaseHas('mcp_oauth_codes', ['digest' => $digest, 'used' => false]);
    $this->assertDatabaseCount('mcp_oauth_grants', 0);
});

it('lleva a la pantalla de consentimiento de la aplicación del recurso pedido', function () {
    $client = oauthClient();
    $query = http_build_query(oauthParams($client, 'zenith'));
    $this->get('/oauth/authorize?'.$query)->assertStatus(503);
    config(['platform.mcp.consent_urls.zenith' => 'https://zenith.ejemplo/mcp-authorize']);
    $this->get('/oauth/authorize?'.$query)->assertRedirect('https://zenith.ejemplo/mcp-authorize?'.$query);
    $this->get('/oauth/authorize?'.http_build_query(oauthParams($client, 'flowt', ['resource' => 'https://otro.ejemplo/mcp'])))->assertStatus(400);
});

it('conecta por OAuth con PKCE, usa el token en el MCP, renueva y se desconecta', function () {
    $user = flowtUser();
    flowtWallet($user, ['name' => 'Principal']);
    $client = oauthClient();
    oauthSession($user);
    $this->postJson('/api/v1/account/mcp-oauth/preview', ['params' => oauthParams($client)])->assertOk()
        ->assertJsonPath('data.application', 'flowt')->assertJsonPath('data.client_name', 'ChatGPT')->assertJsonPath('data.redirect_host', 'chatgpt.com');
    $this->postJson('/api/v1/account/mcp-oauth/preview', ['params' => oauthParams($client, 'flowt', ['code_challenge_method' => 'plain'])])->assertStatus(400)
        ->assertJsonPath('error', 'invalid_request')->assertJsonPath('redirect_to', fn (string $url): bool => str_starts_with($url, oauthRedirect().'?error=invalid_request'));
    $denied = $this->postJson('/api/v1/account/mcp-oauth/decision', ['params' => oauthParams($client), 'approve' => false])->assertOk()->json('data.redirect_to');
    expect($denied)->toContain('error=access_denied')->toContain('state=estado-1');

    [$client, $tokens] = oauthConnect($user);
    expect($tokens['token_type'])->toBe('Bearer')->and($tokens['scope'])->toBe('flowt:read flowt:write')->and($tokens['expires_in'])->toBe(3600);
    $names = collect(mcpCall($tokens['access_token'], 'tools/list')->assertOk()->json('result.tools'))->pluck('name');
    expect($names)->toContain('create_movement');
    // El token es solo de Flowt y no sirve en el resto de la API.
    mcpCall($tokens['access_token'], 'tools/list', [], 'zenith')->assertForbidden();

    // La renovación rota el token; el anterior aún vale un minuto por si se perdió la respuesta, después termina la conexión.
    $renewed = $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $client, 'refresh_token' => $tokens['refresh_token']])->assertOk()->json();
    expect($renewed['refresh_token'])->not->toBe($tokens['refresh_token']);
    mcpCall($renewed['access_token'], 'tools/list')->assertOk();
    $this->travel(2)->minutes();
    $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $client, 'refresh_token' => $tokens['refresh_token']])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    mcpCall($renewed['access_token'], 'tools/list')->assertUnauthorized();
    expect(PersonalAccessToken::query()->count())->toBe(0);

    [, $again] = oauthConnect($user);
    oauthSession($user);
    $connections = $this->getJson('/api/v1/account/mcp-connections')->assertOk()->assertJsonPath('mcp_urls.flowt', config('app.url').'/mcp/flowt')->json('data');
    expect($connections)->toHaveCount(1)->and($connections[0]['client_name'])->toBe('ChatGPT')->and($connections[0]['write'])->toBeTrue();
    $this->getJson('/api/v1/account/mcp-tokens')->assertOk()->assertJsonCount(0, 'data');
    $this->deleteJson('/api/v1/account/mcp-connections/'.$connections[0]['id'])->assertNoContent();
    $this->deleteJson('/api/v1/account/mcp-connections/'.$connections[0]['id'])->assertNotFound();
    mcpCall($again['access_token'], 'tools/list')->assertUnauthorized();
    expect(AuditEntry::query()->whereIn('action', ['platform.mcp_oauth.approved', 'platform.mcp_oauth.revoked'])->count())->toBe(3);
});

it('retira la conexión si un código se usa dos veces y no acepta un verificador distinto', function () {
    $user = flowtUser();
    [$client, $tokens] = oauthConnect($user);
    $this->post('/oauth/token', ['grant_type' => 'authorization_code', 'client_id' => $client, 'code' => $tokens['code'], 'code_verifier' => oauthVerifier()])
        ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    mcpCall($tokens['access_token'], 'tools/list')->assertUnauthorized();

    $client = oauthClient();
    oauthSession($user);
    $redirect = $this->postJson('/api/v1/account/mcp-oauth/decision', ['params' => oauthParams($client), 'approve' => true])->assertOk()->json('data.redirect_to');
    parse_str((string) parse_url($redirect, PHP_URL_QUERY), $query);
    $this->post('/oauth/token', ['grant_type' => 'authorization_code', 'client_id' => $client, 'code' => $query['code'], 'code_verifier' => str_repeat('b', 50)])
        ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    $this->post('/oauth/token', ['grant_type' => 'password', 'client_id' => $client])->assertStatus(400)->assertJsonPath('error', 'unsupported_grant_type');
    $this->post('/oauth/token', ['grant_type' => 'authorization_code', 'client_id' => 'desconocido'])->assertStatus(401)->assertJsonPath('error', 'invalid_client');
});

it('respeta la conexión de solo lectura, el acceso a la aplicación y la revocación del cliente', function () {
    $user = zenithUser();
    [$client, $tokens] = oauthConnect($user, 'zenith', false);
    expect($tokens['scope'])->toBe('zenith:read');
    expect(mcpTool($tokens['access_token'], 'update_weekly_plan', ['weeksCount' => 1], 'zenith')->json('error'))->not->toBeNull();
    mcpCall($tokens['access_token'], 'tools/list', [], 'zenith')->assertOk();
    Auth::forgetGuards();
    $this->post('/oauth/revoke', ['client_id' => $client, 'token' => $tokens['access_token']])->assertOk();
    mcpCall($tokens['access_token'], 'tools/list', [], 'zenith')->assertUnauthorized();

    $other = flowtUser();
    $client = oauthClient();
    oauthSession($other);
    $this->postJson('/api/v1/account/mcp-oauth/decision', ['params' => oauthParams($client, 'zenith'), 'approve' => true])->assertForbidden();
});

it('revoca los códigos, las conexiones y los tokens OAuth al cambiar las credenciales o dar de baja la cuenta', function (string $operation) {
    $user = flowtUser(['password' => 'contraseña-actual-sintetica']);
    $other = flowtUser();
    [$client, $tokens] = oauthConnect($user);
    $pending = oauthCode($user, $client);
    [, $otherTokens] = oauthConnect($other);
    $grantId = DB::table('mcp_oauth_grants')->where('user_id', $user->id)->value('id');

    match ($operation) {
        'cambio de contraseña' => app(ChangePassword::class)->execute($user, $user->session_version, 'contraseña-nueva-sintetica', 'contraseña-actual-sintetica'),
        'restablecimiento' => app(CompletePasswordReset::class)->execute(
            $user->email,
            app(IssuePasswordReset::class)->execute($user, UserFactory::new()->admin()->create())['token'],
            'contraseña-restablecida-sintetica',
        ),
        'deshabilitación' => app(DisableUser::class)->execute($user),
        'borrado' => app(DeleteUser::class)->execute($user),
    };

    $this->assertDatabaseMissing('mcp_oauth_codes', ['user_id' => $user->id]);
    $this->assertDatabaseMissing('mcp_oauth_grants', ['user_id' => $user->id]);
    $this->assertDatabaseMissing('mcp_oauth_refresh_tokens', ['grant_id' => $grantId]);
    expect(PersonalAccessToken::findToken($tokens['access_token']))->toBeNull();
    $this->assertDatabaseHas('mcp_oauth_grants', ['user_id' => $other->id]);
    $this->assertDatabaseHas('mcp_oauth_codes', ['user_id' => $other->id]);
    $this->assertDatabaseHas('mcp_oauth_refresh_tokens', ['digest' => hash('sha256', $otherTokens['refresh_token'])]);
    expect(PersonalAccessToken::findToken($otherTokens['access_token']))->not->toBeNull();
    $this->post('/oauth/token', ['grant_type' => 'authorization_code', 'client_id' => $client, 'code' => $pending, 'code_verifier' => oauthVerifier()])
        ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $client, 'refresh_token' => $tokens['refresh_token']])
        ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
})->with(['cambio de contraseña', 'restablecimiento', 'deshabilitación', 'borrado']);

it('rechaza el canje y la renovación de credenciales persistidas para una cuenta inactiva', function (UserStatus $status) {
    $user = flowtUser();
    [$client, $tokens] = oauthConnect($user);
    $code = oauthCode($user, $client);

    // Simula una cuenta inactiva con credenciales persistidas antes de la revocación de OAuth.
    if ($status === UserStatus::DELETED) {
        $user->delete();
    } else {
        $user->update(['status' => $status]);
    }

    $this->post('/oauth/token', ['grant_type' => 'authorization_code', 'client_id' => $client, 'code' => $code, 'code_verifier' => oauthVerifier()])
        ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $client, 'refresh_token' => $tokens['refresh_token']])
        ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    $this->assertDatabaseCount('mcp_oauth_grants', 1);
    $this->assertDatabaseCount('mcp_oauth_refresh_tokens', 1);
    $this->assertDatabaseCount('personal_access_tokens', 1);
    $this->assertDatabaseHas('mcp_oauth_codes', ['digest' => hash('sha256', $code), 'used' => false]);
})->with([
    'deshabilitada' => [UserStatus::DISABLED],
    'eliminada' => [UserStatus::DELETED],
]);

it('mantiene lectura al renovar solicitando solo escritura', function () {
    $user = flowtUser();
    [$client, $tokens] = oauthConnect($user);

    $renewed = $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $client, 'refresh_token' => $tokens['refresh_token'], 'scope' => 'flowt:write'])
        ->assertOk()->assertJsonPath('scope', 'flowt:read flowt:write')->json();
    expect(PersonalAccessToken::findToken($renewed['access_token'])->abilities)->toBe(['flowt:read', 'flowt:write']);
    $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $client, 'refresh_token' => $renewed['refresh_token'], 'scope' => 'flowt:read'])
        ->assertOk()->assertJsonPath('scope', 'flowt:read');
});
