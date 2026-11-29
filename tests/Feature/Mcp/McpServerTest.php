<?php

use Flowt\Transactions\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Platform\Identity\Actions\DisableUser;
use Platform\Identity\Models\User;
use Platform\Mcp\Actions\IssueMcpToken;
use Zenith\BodyWeight\Models\BodyWeightEntry;

uses(RefreshDatabase::class);

function mcpToken(User $user, string $application = 'flowt', bool $write = false): string
{
    return app(IssueMcpToken::class)->execute($user, $application, 'Pruebas', $write, 30)->plainTextToken;
}

/** @param array<string, mixed> $params */
function mcpCall(string $token, string $method, array $params = [], string $application = 'flowt'): TestResponse
{
    // Cada llamada es una petición nueva: sin usuario recordado de la anterior.
    app('auth')->forgetGuards();

    return test()->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp/'.$application, ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]);
}

/** @param array<string, mixed> $arguments */
function mcpTool(string $token, string $name, array $arguments = [], string $application = 'flowt'): TestResponse
{
    return mcpCall($token, 'tools/call', ['name' => $name, 'arguments' => (object) $arguments], $application);
}

/** @return array<string, mixed> */
function mcpJson(TestResponse $response): array
{
    $response->assertOk();
    expect($response->json('result.isError'))->toBeFalse();

    return json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
}

it('responde a initialize y lista solo las herramientas de lectura con un token de lectura', function () {
    $token = mcpToken(flowtUser());
    mcpCall($token, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'pruebas', 'version' => '1']])
        ->assertOk()->assertJsonPath('result.serverInfo.name', 'Aether Flowt');
    $names = collect(mcpCall($token, 'tools/list')->assertOk()->json('result.tools'))->pluck('name');
    expect($names)->toContain('list_wallets', 'list_transactions')->not->toContain('create_transaction', 'void_transaction');
});

it('consulta los datos propios a través del mismo endpoint que la API', function () {
    $user = flowtUser();
    $wallet = flowtWallet($user, ['name' => 'Principal']);
    flowtWallet(flowtUser(), ['name' => 'Ajena']);
    $data = mcpJson(mcpTool(mcpToken($user), 'list_wallets'));
    expect(collect($data['data'])->pluck('name')->all())->toBe(['Principal'])
        ->and(mcpJson(mcpTool(mcpToken($user), 'get_wallet', ['wallet' => $wallet->id]))['data']['id'])->toBe($wallet->id);
});

it('no permite ver datos ajenos ni identificadores mal formados', function () {
    $user = flowtUser();
    $other = flowtWallet(flowtUser());
    $token = mcpToken($user);
    expect(mcpTool($token, 'get_wallet', ['wallet' => $other->id])->json('result.isError'))->toBeTrue()
        ->and(mcpTool($token, 'get_wallet', ['wallet' => 'no-es-un-uuid'])->json('result.isError'))->toBeTrue();
});

it('escribe solo con permiso de escritura y devuelve los errores de validación', function () {
    $user = flowtUser();
    $wallet = flowtWallet($user, ['name' => 'Principal']);
    $read = mcpToken($user);
    // Sin permiso de escritura la herramienta ni siquiera existe para ese token.
    expect(mcpTool($read, 'create_transaction', ['kind' => 'expense', 'concept' => 'Café', 'amount_minor' => 150, 'wallet_id' => $wallet->id])->json('error'))->not->toBeNull()
        ->and(Transaction::query()->count())->toBe(0);
    $write = mcpToken($user, write: true);
    expect(collect(mcpCall($write, 'tools/list')->json('result.tools'))->pluck('name'))->toContain('create_transaction');
    $created = mcpJson(mcpTool($write, 'create_transaction', ['kind' => 'expense', 'concept' => 'Café', 'amount_minor' => 150, 'wallet_id' => $wallet->id]));
    expect($created['data']['concept'])->toBe('Café')->and(Transaction::query()->where('user_id', $user->id)->count())->toBe(1);
    $invalid = mcpTool($write, 'create_transaction', ['kind' => 'expense', 'concept' => 'Sin importe']);
    expect($invalid->json('result.isError'))->toBeTrue()->and($invalid->json('result.content.0.text'))->toContain('amount_minor');
    $void = mcpTool($write, 'void_transaction', ['transaction' => $created['data']['id']]);
    expect($void->json('result.isError'))->toBeFalse()->and(Transaction::query()->value('status'))->toBe('voided');
});

it('rechaza la cookie de sesión, tokens de otra aplicación, cuentas sin acceso y tokens caducados', function () {
    $user = flowtUser();
    $this->actingAs($user)->postJson('/mcp/flowt', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertUnauthorized();
    $zenith = zenithUser();
    mcpCall(mcpToken($zenith, 'zenith'), 'tools/list')->assertForbidden();
    $withoutAccess = userWithoutFlowt();
    mcpCall(mcpToken($withoutAccess), 'tools/list')->assertForbidden();
    $token = mcpToken($user);
    PersonalAccessToken::query()->update(['expires_at' => now()->subMinute()]);
    mcpCall($token, 'tools/list')->assertUnauthorized();
});

it('los tokens MCP no sirven en el resto de la API', function () {
    $user = flowtUser();
    $token = mcpToken($user, write: true);
    $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/v1/flowt/wallets')->assertUnauthorized();
    $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/v1/account/mcp-tokens')->assertUnauthorized();
});

it('deshabilitar la cuenta revoca sus tokens', function () {
    $user = flowtUser();
    $token = mcpToken($user);
    app(DisableUser::class)->execute($user);
    expect(PersonalAccessToken::query()->count())->toBe(0);
    mcpCall($token, 'tools/list')->assertUnauthorized();
});

it('el servidor de Zenith registra pesos y consulta entrenamientos', function () {
    $user = zenithUser();
    $token = mcpToken($user, 'zenith', true);
    $result = mcpTool($token, 'put_body_weight', ['date' => '2026-10-12', 'weight_kg' => 80.5], 'zenith');
    expect($result->json('result.isError'))->toBeFalse()
        ->and(BodyWeightEntry::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and(mcpJson(mcpTool($token, 'list_workouts', [], 'zenith')))->toHaveKey('data');
    mcpCall($token, 'tools/list')->assertForbidden();
});

it('lee la carpeta de la Renta y marca un movimiento para la Renta', function () {
    $user = flowtUser();
    $wallet = flowtWallet($user, ['name' => 'Principal']);
    $write = mcpToken($user, write: true);
    $movement = mcpJson(mcpTool($write, 'create_transaction', ['kind' => 'expense', 'concept' => 'Cruz Roja', 'amount_minor' => 5000, 'wallet_id' => $wallet->id, 'occurred_at' => '2026-06-01T12:00:00Z']))['data'];
    expect(collect(mcpCall(mcpToken($user), 'tools/list')->json('result.tools'))->pluck('name'))->toContain('get_tax_report')->not->toContain('set_tax_kind');
    $marked = mcpJson(mcpTool($write, 'set_tax_kind', ['transaction' => $movement['id'], 'tax_kind' => 'donation']));
    expect($marked['data']['tax']['kind'])->toBe('donation')->and($marked['data']['tax']['source'])->toBe('user');
    $report = mcpJson(mcpTool($write, 'get_tax_report', ['year' => 2026]));
    expect(json_encode($report))->toContain('donation')->toContain('Cruz Roja');
    expect(mcpJson(mcpTool($write, 'set_tax_kind', ['transaction' => $movement['id'], 'tax_kind' => null]))['data']['tax']['kind'])->toBeNull()
        ->and(mcpTool($write, 'set_tax_kind', ['transaction' => $movement['id'], 'tax_kind' => 'inventado'])->json('result.isError'))->toBeTrue();
});
