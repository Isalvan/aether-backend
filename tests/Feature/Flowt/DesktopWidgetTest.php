<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;

uses(RefreshDatabase::class);

function widgetGet(string $token): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withHeaders(['Authorization' => 'Bearer '.$token, 'Origin' => 'http://tauri.localhost'])->getJson('/widget/flowt/summary');
}

it('devuelve las carteras activas propias con su saldo y cabeceras CORS', function () {
    $user = flowtUser();
    $main = flowtWallet($user, ['name' => 'Principal', 'wallet_type' => 'primary']);
    flowtWallet($user, ['name' => 'Cerrada', 'is_active' => false]);
    flowtWallet(flowtUser(), ['name' => 'Ajena']);
    flowtPosted($user, 'income', 12345, [$main->id => 12345]);

    $response = widgetGet(mcpToken($user))->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertJsonPath('data.wallets.0.name', 'Principal')
        ->assertJsonPath('data.wallets.0.balance_minor', 12345)
        ->assertJsonPath('data.wallet_totals.0.balance_minor', 12345);
    expect(collect($response->json('data.wallets'))->pluck('name')->all())->toBe(['Principal'])
        ->and($response->json('data.wallets.0'))->not->toHaveKey('id');
});

it('con format=text devuelve el mismo JSON como texto plano para Seelen UI', function () {
    $user = flowtUser();
    flowtWallet($user, ['name' => 'Principal', 'wallet_type' => 'primary']);
    $token = mcpToken($user);
    app('auth')->forgetGuards();
    $response = $this->withHeaders(['Authorization' => 'Bearer '.$token])->get('/widget/flowt/summary?format=text')->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', '*');
    expect($response->headers->get('Content-Type'))->toStartWith('text/plain')
        ->and(json_decode($response->getContent(), true)['data']['wallets'][0]['name'])->toBe('Principal');
});

it('responde a la petición previa de CORS sin pedir token', function () {
    $this->call('OPTIONS', '/widget/flowt/summary', server: ['HTTP_ORIGIN' => 'http://tauri.localhost', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET'])
        ->assertNoContent()
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertHeader('Access-Control-Allow-Headers', 'Authorization, Accept, Content-Type');
});

it('rechaza la cookie de sesión, tokens de Zenith, cuentas sin Flowt y tokens caducados', function () {
    $user = flowtUser();
    $this->actingAs($user)->getJson('/widget/flowt/summary')->assertUnauthorized();
    widgetGet(mcpToken(zenithUser(), 'zenith'))->assertForbidden();
    widgetGet(mcpToken(userWithoutFlowt()))->assertForbidden();
    widgetGet('no-es-un-token')->assertUnauthorized()->assertHeader('Access-Control-Allow-Origin', '*');
    $token = mcpToken($user);
    PersonalAccessToken::query()->update(['expires_at' => now()->subMinute()]);
    widgetGet($token)->assertUnauthorized();
});

it('el token del widget sigue sin servir en el resto de la API', function () {
    $token = mcpToken(flowtUser());
    app('auth')->forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/v1/flowt/wallets')->assertUnauthorized();
});
