<?php

use Database\Factories\UserFactory;
use Flowt\Mail\Actions\NotifyNewMailMovements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Platform\Notifications\Actions\SendPush;
use Platform\Notifications\Models\PushDevice;

uses(RefreshDatabase::class);

function pushLogin($test, $user): void
{
    Auth::forgetGuards();
    $test->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
}

beforeEach(function () {
    flowtApplication();
    zenithApplication();
});

/** Cuenta de servicio de mentira con una clave RSA generada para la prueba. */
function fakeFcmCredentials(): void
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    $path = tempnam(sys_get_temp_dir(), 'fcm');
    file_put_contents($path, json_encode(['project_id' => 'flowt-test', 'client_email' => 'push@flowt-test.iam.gserviceaccount.com',
        'private_key' => $pem, 'token_uri' => 'https://oauth2.googleapis.com/token']));
    config(['services.fcm.credentials' => $path]);
}

it('registers, moves and forgets a phone token without exposing it', function () {
    $one = UserFactory::new()->create();
    $two = UserFactory::new()->create();
    $token = str_repeat('t', 152);
    pushLogin($this, $one);
    $this->putJson('/api/v1/account/push-devices', ['application' => 'flowt', 'token' => $token])->assertNoContent();
    $this->putJson('/api/v1/account/push-devices', ['application' => 'flowt', 'token' => $token])->assertNoContent();
    $device = PushDevice::query()->sole();
    expect($device->user_id)->toBe($one->id)->and($device->platform)->toBe('android')->and($device->token)->toBe($token)
        ->and(DB::table('push_devices')->value('token'))->not->toContain('tttt');

    pushLogin($this, $two);
    $this->putJson('/api/v1/account/push-devices', ['application' => 'flowt', 'token' => $token, 'platform' => 'android'])->assertNoContent();
    expect(PushDevice::query()->sole()->user_id)->toBe($two->id);

    pushLogin($this, $one);
    $this->deleteJson('/api/v1/account/push-devices', ['token' => $token])->assertNoContent();
    expect(PushDevice::query()->count())->toBe(1);
    pushLogin($this, $two);
    $this->deleteJson('/api/v1/account/push-devices', ['token' => $token])->assertNoContent();
    expect(PushDevice::query()->count())->toBe(0);
});

it('validates push registrations and requires a session', function () {
    $this->putJson('/api/v1/account/push-devices', ['application' => 'flowt', 'token' => str_repeat('t', 40)])->assertUnauthorized();
    pushLogin($this, UserFactory::new()->create());
    $this->putJson('/api/v1/account/push-devices', ['application' => 'nope', 'token' => 'short', 'platform' => 'symbian'])
        ->assertUnprocessable()->assertJsonValidationErrors(['application', 'token', 'platform']);
});

it('sends nothing without FCM credentials', function () {
    config(['services.fcm.credentials' => null]);
    $user = UserFactory::new()->create();
    PushDevice::query()->create(['user_id' => $user->id, 'application_key' => 'flowt', 'token_hash' => PushDevice::hashToken('a'), 'token' => 'a', 'platform' => 'android', 'last_seen_at' => now()]);
    Http::fake();
    expect(app(SendPush::class)->execute($user->id, 'flowt', 'Título', 'Cuerpo'))->toBe(0);
    Http::assertNothingSent();
});

it('delivers to every phone of the account and app and drops tokens FCM rejects', function () {
    fakeFcmCredentials();
    $user = UserFactory::new()->create();
    $other = UserFactory::new()->create();
    foreach ([[$user, 'flowt', 'vivo'], [$user, 'flowt', 'muerto'], [$user, 'flowt', 'caido'], [$user, 'zenith', 'zenith'], [$other, 'flowt', 'ajeno']] as [$owner, $app, $token]) {
        PushDevice::query()->create(['user_id' => $owner->id, 'application_key' => $app, 'token_hash' => PushDevice::hashToken($token), 'token' => $token, 'platform' => 'android', 'last_seen_at' => now()]);
    }
    Http::fake([
        'oauth2.googleapis.com/token' => Http::response(['access_token' => 'acceso', 'expires_in' => 3600]),
        'fcm.googleapis.com/*' => function ($request) {
            return match ($request['message']['token']) {
                'vivo' => Http::response(['name' => 'projects/flowt-test/messages/1']),
                'muerto' => Http::response(['error' => ['code' => 404, 'status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404),
                default => Http::response(['error' => ['code' => 503, 'status' => 'UNAVAILABLE']], 503),
            };
        },
    ]);

    $sent = app(NotifyNewMailMovements::class)->execute($user->id, [['kind' => 'expense', 'amount_minor' => 1234, 'concept' => 'Mercado', 'currency' => 'EUR']]);

    expect($sent)->toBe(1)
        ->and(PushDevice::query()->pluck('token')->sort()->values()->all())->toBe(['ajeno', 'caido', 'vivo', 'zenith']);
    Http::assertSent(fn ($request) => str_contains($request->url(), 'projects/flowt-test/messages:send')
        && $request->hasHeader('Authorization', 'Bearer acceso')
        && $request['message']['notification'] === ['title' => 'Gasto de 12,34 €', 'body' => 'Mercado']
        && $request['message']['android']['notification'] === ['channel_id' => 'movimientos', 'visibility' => 'PRIVATE']
        && $request['message']['data'] === ['tipo' => 'movimientos']);
    Http::assertSent(fn ($request) => $request->url() === 'https://oauth2.googleapis.com/token'
        && $request['grant_type'] === 'urn:ietf:params:oauth:grant-type:jwt-bearer' && substr_count($request['assertion'], '.') === 2);
});

it('writes the same notification text as the previous Android pushes', function () {
    expect(NotifyNewMailMovements::text([]))->toBeNull()
        ->and(NotifyNewMailMovements::text([['kind' => 'income', 'amount_minor' => 123450, 'concept' => '  Nómina ']]))->toBe(['Ingreso de 1.234,50 €', 'Nómina'])
        ->and(NotifyNewMailMovements::text([['kind' => 'expense', 'amount_minor' => 500, 'concept' => '']]))->toBe(['Gasto de 5,00 €', 'Sin concepto'])
        ->and(NotifyNewMailMovements::text([
            ['kind' => 'expense', 'amount_minor' => 1050, 'concept' => 'Café'],
            ['kind' => 'income', 'amount_minor' => 2000, 'concept' => 'Bizum'],
        ]))->toBe(['2 movimientos nuevos', '−10,50 € Café · +20,00 € Bizum']);
    $long = NotifyNewMailMovements::text(array_fill(0, 20, ['kind' => 'expense', 'amount_minor' => 100, 'concept' => 'Concepto largo de prueba']));
    expect(mb_strlen($long[1]))->toBeLessThanOrEqual(240)->and($long[1])->toEndWith('…');
});
