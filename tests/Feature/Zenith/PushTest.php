<?php

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Platform\Accounts\Models\UserPreference;
use Zenith\Push\Actions\RestAlarms;
use Zenith\Push\Models\PushSubscription;
use Zenith\Push\Models\RestAlarm;
use Zenith\Push\WebPush;
use Zenith\Settings\Models\UserSettings;

uses(RefreshDatabase::class);

// RFC 8291, apéndice A.
const PUSH_SENDER_PUBLIC = 'BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8';
const PUSH_SENDER_PRIVATE = 'yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw';
const PUSH_RECEIVER = ['p256dh' => 'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4', 'auth' => 'BTBZMqHH6r4Tts7J_aSIgg'];

function pushDevice(string $endpoint = 'https://push.example.net/send/123'): array
{
    return ['endpoint' => $endpoint, 'keys' => PUSH_RECEIVER, 'user_agent' => 'Navegador de prueba'];
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-13T12:00:00Z'));
    config(['zenith.push' => ['vapid_public_key' => PUSH_SENDER_PUBLIC, 'vapid_private_key' => PUSH_SENDER_PRIVATE, 'vapid_subject' => 'https://zenith.example', 'allowed_hosts' => ['push.example.net']]]);
});

it('reproduces the RFC 8291 test vector byte for byte', function () {
    $body = WebPush::encrypt(PUSH_RECEIVER, 'When I grow up, I want to be a watermelon', WebPush::fromBase64url('DGv6ra1nlYgDCS1FRnbzlw'),
        ['public' => PUSH_SENDER_PUBLIC, 'private' => PUSH_SENDER_PRIVATE]);
    expect(WebPush::toBase64url($body))->toBe('DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN');
    // With a random ephemeral key the size is the same.
    expect(strlen(WebPush::encrypt(PUSH_RECEIVER, 'When I grow up, I want to be a watermelon')))->toBe(144);
});

it('signs a verifiable ES256 VAPID token for the push service origin', function () {
    $jwt = WebPush::vapidJwt('https://push.example.net/send/123', PUSH_SENDER_PUBLIC, PUSH_SENDER_PRIVATE, 'https://zenith.example', 1792310400);
    [$header, $claims, $signature] = explode('.', $jwt);
    expect(json_decode(WebPush::fromBase64url($header), true))->toBe(['typ' => 'JWT', 'alg' => 'ES256'])
        ->and(json_decode(WebPush::fromBase64url($claims), true))->toBe(['aud' => 'https://push.example.net', 'exp' => 1792310400 + 43200, 'sub' => 'https://zenith.example']);
    $raw = WebPush::fromBase64url($signature);
    expect(strlen($raw))->toBe(64);
    $integer = function (string $value): string {
        $value = ltrim($value, "\0");
        $value = ord($value[0]) & 0x80 ? "\0".$value : $value;

        return "\x02".chr(strlen($value)).$value;
    };
    $der = $integer(substr($raw, 0, 32)).$integer(substr($raw, 32));
    $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').WebPush::point(PUSH_SENDER_PUBLIC)), 64, "\n")."-----END PUBLIC KEY-----\n";
    expect(openssl_verify($header.'.'.$claims, "\x30".chr(strlen($der)).$der, $pem, OPENSSL_ALGO_SHA256))->toBe(1);
});

it('subscribes, renews and unsubscribes devices without exposing their keys', function () {
    $user = zenithUser();
    loginZenith($this, $user);
    $this->getJson('/api/v1/zenith/push/config')->assertOk()->assertExactJson(['data' => ['enabled' => true, 'vapid_public_key' => PUSH_SENDER_PUBLIC, 'devices_count' => 0]]);
    $first = $this->putJson('/api/v1/zenith/push/subscriptions', pushDevice())->assertOk()
        ->assertJsonPath('data.user_agent', 'Navegador de prueba')->assertJsonMissingPath('data.keys')->assertJsonMissingPath('data.endpoint')->json('data');
    $this->putJson('/api/v1/zenith/push/subscriptions', [...pushDevice(), 'user_agent' => null])->assertOk()->assertJsonPath('data.id', $first['id']);
    expect(PushSubscription::query()->count())->toBe(1);
    $this->getJson('/api/v1/zenith/push/config')->assertJsonPath('data.devices_count', 1);

    // The same browser signed in with another account moves the device to it.
    $other = zenithUser();
    loginZenith($this, $other);
    $this->putJson('/api/v1/zenith/push/subscriptions', pushDevice())->assertOk();
    expect(PushSubscription::query()->sole()->user_id)->toBe($other->id);
    $this->deleteJson('/api/v1/zenith/push/subscriptions', ['endpoint' => 'https://push.example.net/send/123'])->assertNoContent();
    $this->deleteJson('/api/v1/zenith/push/subscriptions', ['endpoint' => 'https://push.example.net/send/123'])->assertNoContent();
    expect(PushSubscription::query()->count())->toBe(0);
});

it('rejects invalid subscriptions', function (array $body, string $field) {
    loginZenith($this, zenithUser());
    $this->putJson('/api/v1/zenith/push/subscriptions', $body)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    [['keys' => PUSH_RECEIVER], 'endpoint'],
    [[...pushDevice('http://push.example.net/1')], 'endpoint'],
    // Solo servicios push admitidos: nada de hosts internos, IP, otros puertos ni credenciales en la URL (SSRF).
    [[...pushDevice('https://reverb:8080/apps')], 'endpoint'],
    [[...pushDevice('https://127.0.0.1/send')], 'endpoint'],
    [[...pushDevice('https://[::1]/send')], 'endpoint'],
    [[...pushDevice('https://push.example.net:8443/send')], 'endpoint'],
    [[...pushDevice('https://user:secret@push.example.net/send')], 'endpoint'],
    [[...pushDevice('https://push.example.net.evil.test/send')], 'endpoint'],
    [[...pushDevice('https://evil.test/push.example.net')], 'endpoint'],
    [['endpoint' => 'https://push.example.net/1', 'keys' => ['p256dh' => 'AAAA', 'auth' => PUSH_RECEIVER['auth']]], 'keys.p256dh'],
    [['endpoint' => 'https://push.example.net/1', 'keys' => ['p256dh' => PUSH_RECEIVER['p256dh'], 'auth' => 'x']], 'keys.auth'],
]);

it('limits the number of devices per account', function () {
    $user = zenithUser();
    loginZenith($this, $user);
    foreach (range(1, 20) as $i) {
        $this->putJson('/api/v1/zenith/push/subscriptions', pushDevice('https://push.example.net/'.$i))->assertOk();
    }
    $this->putJson('/api/v1/zenith/push/subscriptions', pushDevice('https://push.example.net/21'))->assertUnprocessable()->assertJsonValidationErrors('endpoint');
    $this->putJson('/api/v1/zenith/push/subscriptions', pushDevice('https://push.example.net/20'))->assertOk();
});

it('sends a test notification to every device and removes the ones that no longer exist', function () {
    Http::fake(['https://push.example.net/ok' => Http::response(null, 201), 'https://push.example.net/gone' => Http::response(null, 410), 'https://push.example.net/down' => Http::response(null, 503)]);
    $user = zenithUser();
    loginZenith($this, $user);
    foreach (['ok', 'gone', 'down'] as $name) {
        $this->putJson('/api/v1/zenith/push/subscriptions', pushDevice('https://push.example.net/'.$name))->assertOk();
    }
    $this->postJson('/api/v1/zenith/push/test')->assertOk()->assertExactJson(['data' => ['sent' => 1, 'failed' => 2, 'removed' => 1]]);
    expect(PushSubscription::query()->count())->toBe(2);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://push.example.net/ok' && $request->method() === 'POST'
        && $request->header('Content-Encoding') === ['aes128gcm'] && $request->header('TTL') === ['3600'] && $request->header('Urgency') === ['high']
        && str_starts_with($request->header('Authorization')[0], 'vapid t=') && str_ends_with($request->header('Authorization')[0], ', k='.PUSH_SENDER_PUBLIC)
        && strlen($request->body()) > 86);

    config(['zenith.push.vapid_private_key' => null]);
    $this->postJson('/api/v1/zenith/push/test')->assertStatus(503);
    $this->getJson('/api/v1/zenith/push/config')->assertJsonPath('data.enabled', false)->assertJsonPath('data.vapid_public_key', null);
});

it('schedules, replaces, cancels and sends the rest alarm once', function () {
    Http::fake(['*' => Http::response(null, 201)]);
    $user = zenithUser();
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/push/subscriptions', pushDevice())->assertOk();
    $this->putJson('/api/v1/zenith/push/rest', ['fire_at' => '2026-10-13T12:01:00Z', 'exercise_name' => '  Press banca ', 'target_seconds' => 90])->assertOk()
        ->assertExactJson(['data' => ['scheduled' => true, 'fire_at' => '2026-10-13T12:01:00.000000Z']]);
    $this->putJson('/api/v1/zenith/push/rest', ['fire_at' => '2026-10-13T12:02:00Z', 'exercise_name' => 'Sentadilla', 'target_seconds' => 120])->assertOk();
    $alarm = RestAlarm::query()->sole();
    expect($alarm->fire_at->toISOString())->toBe('2026-10-13T12:02:00.000000Z')
        ->and($alarm->exercise_name)->toBe('Sentadilla')
        ->and($alarm->target_seconds)->toBe(120);

    expect(app(RestAlarms::class)->sendDue(CarbonImmutable::parse('2026-10-13T12:01:59Z')))->toBe(0);
    Http::assertNothingSent();
    expect(app(RestAlarms::class)->sendDue(CarbonImmutable::parse('2026-10-13T12:02:00Z')))->toBe(1)
        ->and(app(RestAlarms::class)->sendDue(CarbonImmutable::parse('2026-10-13T12:03:00Z')))->toBe(0);
    Http::assertSentCount(1);
    expect(RestAlarm::query()->count())->toBe(0)
        ->and(RestAlarms::payload('Press banca', 90))->toBe(['title' => 'Descanso terminado', 'body' => 'Press banca · 1:30 — a por la siguiente serie', 'url' => '/', 'tag' => 'zenith-rest'])
        ->and(RestAlarms::payload('', 0)['body'])->toBe('A por la siguiente serie');

    $this->putJson('/api/v1/zenith/push/rest', ['fire_at' => '2026-10-13T12:05:00Z'])->assertOk();
    $this->deleteJson('/api/v1/zenith/push/rest')->assertNoContent();
    expect(RestAlarm::query()->count())->toBe(0);
    $this->artisan('zenith:push:rest-alarms', ['--once' => true])->assertExitCode(0);
});

it('rejects rest alarms outside the five seconds to fifteen minutes window', function (array $body, string $field) {
    loginZenith($this, zenithUser());
    $this->putJson('/api/v1/zenith/push/rest', $body)->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(RestAlarm::query()->count())->toBe(0);
})->with([
    [['fire_at' => '2026-10-13T12:00:04Z'], 'fire_at'],
    [['fire_at' => '2026-10-13T12:15:01Z'], 'fire_at'],
    [['fire_at' => 'luego'], 'fire_at'],
    [['fire_at' => '2026-10-13T12:01:00Z', 'target_seconds' => 901], 'target_seconds'],
    [['fire_at' => '2026-10-13T12:01:00Z', 'exercise_name' => str_repeat('a', 121)], 'exercise_name'],
]);

it('replaces an expired rest alarm that the daemon has not claimed yet', function () {
    Http::fake();
    $user = zenithUser();
    loginZenith($this, $user);
    $alarms = app(RestAlarms::class);
    $alarms->schedule($user->id, CarbonImmutable::parse('2026-10-13T11:59:00Z'), 'Press banca', 60);

    $this->putJson('/api/v1/zenith/push/rest', [
        'fire_at' => '2026-10-13T12:02:00.123Z', 'exercise_name' => 'Sentadilla', 'target_seconds' => 120,
    ])->assertOk()->assertJsonPath('data.fire_at', '2026-10-13T12:02:00.123000Z');

    $alarm = RestAlarm::query()->sole();
    expect($alarm->fire_at->toISOString())->toBe('2026-10-13T12:02:00.123000Z')
        ->and($alarm->exercise_name)->toBe('Sentadilla')
        ->and($alarm->target_seconds)->toBe(120)
        ->and($alarms->sendDue())->toBe(0);
    Http::assertNothingSent();
});

it('sends the daily push reminder within ten minutes of the chosen local time, once a day', function () {
    Http::fake(['*' => Http::response(null, 201)]);
    $user = zenithUser();
    UserPreference::query()->updateOrCreate(['user_id' => $user->id], ['timezone' => 'Europe/Madrid']);
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/settings', ['internal_reminders_enabled' => true, 'reminder_time' => '18:30', 'reminder_days' => [2]])->assertOk();
    $this->putJson('/api/v1/zenith/push/subscriptions', pushDevice())->assertOk();
    // Tuesday 13 October 2026: 18:30 in Madrid is 16:30 UTC.
    foreach (['2026-10-13T16:29:00Z' => 0, '2026-10-13T16:40:00Z' => 0, '2026-10-13T16:35:00Z' => 1, '2026-10-13T16:38:00Z' => 1, '2026-10-20T16:30:00Z' => 2] as $at => $count) {
        $this->travelTo(CarbonImmutable::parse($at));
        $this->artisan('zenith:push:reminders')->assertExitCode(0);
        Http::assertSentCount($count);
    }
    // Wednesday is not a chosen day.
    $this->travelTo(CarbonImmutable::parse('2026-10-21T16:31:00Z'));
    $this->artisan('zenith:push:reminders')->assertExitCode(0);
    Http::assertSentCount(2);
    expect(UserSettings::query()->sole()->getAttribute('last_push_reminder_on'))->toBe('2026-10-20');
});

it('sends a 23:58 push reminder at local midnight and claims the previous date', function () {
    Http::fake(['*' => Http::response(null, 201)]);
    $user = zenithUser();
    UserPreference::query()->updateOrCreate(['user_id' => $user->id], ['timezone' => 'Europe/Madrid']);
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/settings', ['internal_reminders_enabled' => true, 'reminder_time' => '23:58', 'reminder_days' => [2]])->assertOk();
    $this->putJson('/api/v1/zenith/push/subscriptions', pushDevice())->assertOk();

    // Tuesday 22:00 UTC is Wednesday 00:00 in Madrid.
    $this->travelTo(CarbonImmutable::parse('2026-10-13T22:00:00Z'));
    $this->artisan('zenith:push:reminders')->assertSuccessful();
    $this->travelTo(CarbonImmutable::parse('2026-10-13T22:05:00Z'));
    $this->artisan('zenith:push:reminders')->assertSuccessful();

    Http::assertSentCount(1);
    expect(UserSettings::query()->sole()->getAttribute('last_push_reminder_on'))->toBe('2026-10-13');
});

it('schedules push reminders in the background with a ten-minute overlap lock', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains($event->command ?? '', 'zenith:push:reminders'));
    expect($event)->not->toBeNull()->and($event->expression)->toBe('*/5 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()->and($event->expiresAt)->toBe(10)
        ->and($event->runInBackground)->toBeTrue();
});

it('accepts the browser push services by default and rejects any other host', function (string $endpoint, bool $allowed) {
    config(['zenith.push.allowed_hosts' => ['fcm.googleapis.com', 'updates.push.services.mozilla.com', 'web.push.apple.com', '*.push.apple.com', '*.notify.windows.com']]);
    expect(WebPush::allowedEndpoint($endpoint))->toBe($allowed);
})->with([
    ['https://fcm.googleapis.com/fcm/send/abc:def', true],
    ['https://updates.push.services.mozilla.com/wpush/v2/gAAAA', true],
    ['https://web.push.apple.com/QGuQyavXutnMH', true],
    ['https://wns2-par02p.notify.windows.com/w/?token=abc', true],
    ['https://FCM.googleapis.com./fcm/send/abc', true],
    ['https://notify.windows.com.evil.test/w', false],
    ['https://evilnotify.windows.com/w', false],
    ['https://fcm.googleapis.com:444/fcm/send/abc', false],
    ['https://169.254.169.254/latest/meta-data', false],
    ['http://fcm.googleapis.com/fcm/send/abc', false],
    ['https://fcm.googleapis.com\\@evil.test/', false],
]);

it('does not send to a stored endpoint whose host is no longer allowed', function () {
    Http::fake();
    loginZenith($this, zenithUser());
    $this->putJson('/api/v1/zenith/push/subscriptions', pushDevice('https://push.example.net/old'))->assertOk();
    config(['zenith.push.allowed_hosts' => ['fcm.googleapis.com']]);
    $this->postJson('/api/v1/zenith/push/test')->assertOk()->assertJsonPath('data.sent', 0)->assertJsonPath('data.failed', 1);
    Http::assertNothingSent();
});
