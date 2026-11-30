<?php

use Flowt\Transactions\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Platform\Identity\Actions\DisableUser;
use Zenith\BodyWeight\Models\BodyWeightEntry;

uses(RefreshDatabase::class);

it('responde a initialize y lista solo las herramientas de lectura con un token de lectura', function () {
    $token = mcpToken(flowtUser());
    mcpCall($token, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'pruebas', 'version' => '1']])
        ->assertOk()->assertJsonPath('result.serverInfo.name', 'Aether Flowt');
    $names = collect(mcpCall($token, 'tools/list')->assertOk()->json('result.tools'))->pluck('name');
    expect($names)->toContain('list_huchas', 'list_movements')->not->toContain('create_movement', 'delete_movement');
});

it('consulta los datos propios a través del mismo endpoint que la API', function () {
    $user = flowtUser();
    $wallet = flowtWallet($user, ['name' => 'Principal']);
    flowtWallet(flowtUser(), ['name' => 'Ajena']);
    $data = mcpJson(mcpTool(mcpToken($user), 'list_huchas'));
    expect(collect($data['items'])->pluck('nombre')->all())->toBe(['Principal']);
});

it('no permite ver datos ajenos ni identificadores mal formados', function () {
    $user = flowtUser();
    $stranger = flowtUser();
    $other = flowtPosted($stranger, 'expense', 100, [flowtWallet($stranger)->id => -100]);
    $token = mcpToken($user);
    expect(mcpTool($token, 'get_movement', ['movement_id' => $other->id])->json('result.isError'))->toBeTrue()
        ->and(mcpTool($token, 'get_movement', ['movement_id' => 'no-es-un-uuid'])->json('result.isError'))->toBeTrue();
});

it('escribe solo con permiso de escritura y devuelve los errores de validación', function () {
    $user = flowtUser();
    $wallet = flowtWallet($user, ['name' => 'Principal', 'wallet_type' => 'primary']);
    $read = mcpToken($user);
    $movement = ['tipo' => 'gasto', 'concepto' => 'Café', 'importe' => 1.5, 'fecha_operacion' => '2026-11-01', 'hucha_id' => $wallet->id];
    // Sin permiso de escritura la herramienta ni siquiera existe para ese token.
    expect(mcpTool($read, 'create_movement', $movement)->json('error'))->not->toBeNull()
        ->and(Transaction::query()->count())->toBe(0);
    $write = mcpToken($user, write: true);
    expect(collect(mcpCall($write, 'tools/list')->json('result.tools'))->pluck('name'))->toContain('create_movement');
    $created = mcpJson(mcpTool($write, 'create_movement', $movement))['movement'];
    expect($created['concepto'])->toBe('Café')->and($created['importe'])->toEqual(1.5)
        ->and(Transaction::query()->where('user_id', $user->id)->value('amount_minor'))->toBe(150);
    $missing = mcpTool($write, 'create_movement', ['tipo' => 'gasto', 'concepto' => 'Sin importe', 'fecha_operacion' => '2026-11-01']);
    expect($missing->json('result.isError'))->toBeTrue()->and($missing->json('result.content.0.text'))->toContain('importe');
    expect(mcpTool($write, 'create_movement', [...$movement, 'inventado' => 1])->json('result.isError'))->toBeTrue();
    expect(mcpTool($write, 'delete_movement', ['movement_id' => $created['id']])->json('result.isError'))->toBeFalse()
        ->and(Transaction::query()->value('status'))->toBe('voided');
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
    $result = mcpTool($token, 'log_weight', ['date' => '2026-10-12', 'weight' => 80.5], 'zenith');
    expect($result->json('result.isError'))->toBeFalse()
        ->and(BodyWeightEntry::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and(mcpTool($token, 'get_fitness_history', [], 'zenith')->json('result.structuredContent'))->toHaveKey('workouts');
    mcpCall($token, 'tools/list')->assertForbidden();
});

it('lee la carpeta de la Renta y marca un movimiento para la Renta', function () {
    $user = flowtUser();
    flowtWallet($user, ['name' => 'Principal', 'wallet_type' => 'primary']);
    $write = mcpToken($user, write: true);
    $movement = mcpJson(mcpTool($write, 'create_movement', ['tipo' => 'gasto', 'concepto' => 'Cruz Roja', 'importe' => 50, 'fecha_operacion' => '2026-06-01']))['movement'];
    expect(collect(mcpCall(mcpToken($user), 'tools/list')->json('result.tools'))->pluck('name'))->toContain('get_renta')->not->toContain('set_renta');
    expect(mcpJson(mcpTool($write, 'set_renta', ['movement_id' => $movement['id'], 'renta' => 'donativo']))['renta_cuenta'])->toBe(['tipo' => 'donativo', 'origen' => 'usuario']);
    expect(json_encode(mcpJson(mcpTool($write, 'get_renta', ['year' => 2026]))))->toContain('donativo')->toContain('Cruz Roja');
    expect(mcpJson(mcpTool($write, 'set_renta', ['movement_id' => $movement['id'], 'renta' => null]))['renta'])->toBeNull()
        ->and(mcpTool($write, 'set_renta', ['movement_id' => $movement['id'], 'renta' => 'inventado'])->json('result.isError'))->toBeTrue();
});
