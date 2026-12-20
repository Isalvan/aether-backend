<?php

use Flowt\Settings\Models\FlowtSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Auth;
use Platform\Audit\Models\AuditEntry;

uses(RefreshDatabase::class);

function settingsLogin($test, $user): void
{
    Auth::forgetGuards();
    $test->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
}

beforeEach(function () {
    $this->withoutMiddleware(ThrottleRequests::class);
});

it('returns defaults without inserting a row and saves partial settings', function () {
    $user = flowtUser();
    settingsLogin($this, $user);
    $this->getJson('/api/v1/flowt/settings')->assertOk()->assertJsonPath('data.base_currency', 'EUR')->assertJsonPath('data.period_start', 1)->assertJsonPath('data.has_pin', false);
    expect(FlowtSettings::query()->whereKey($user->id)->exists())->toBeFalse();
    $this->putJson('/api/v1/flowt/settings', ['weekly_hours' => 40])->assertOk()->assertJsonPath('data.weekly_hours', 40)->assertJsonPath('data.small_purchase_threshold_minor', 1000);
});

it('validates every settings field and rejects an empty body', function (array $body, string $field) {
    settingsLogin($this, flowtUser());
    $this->putJson('/api/v1/flowt/settings', $body)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    [['period_start' => 0], 'period_start'], [['period_start' => 29], 'period_start'], [['period_start' => 'nomina'], 'period_start'], [['period_start' => null], 'period_start'],
    [['weekly_hours' => 0], 'weekly_hours'], [['weekly_hours' => 81], 'weekly_hours'],
    [['small_purchase_threshold_minor' => 99], 'small_purchase_threshold_minor'], [['small_purchase_threshold_minor' => 10001], 'small_purchase_threshold_minor'], [['small_purchase_threshold_minor' => 100.5], 'small_purchase_threshold_minor'], [['small_purchase_threshold_minor' => null], 'small_purchase_threshold_minor'],
    [['highlighted_figure' => "a\nb"], 'highlighted_figure'], [['highlighted_figure' => str_repeat('x', 129)], 'highlighted_figure'], [['base_currency' => 'JPY'], 'base_currency'], [['base_currency' => null], 'base_currency'], [[], 'settings'],
]);

it('isolates settings between accounts and denies users without Flowt', function () {
    $one = flowtUser();
    $two = flowtUser();
    settingsLogin($this, $one);
    $this->putJson('/api/v1/flowt/settings', ['base_currency' => 'USD'])->assertOk();
    expect(FlowtSettings::forUser($two->id)->base_currency)->toBe('EUR');
    Auth::forgetGuards();
    settingsLogin($this, userWithoutFlowt());
    $this->getJson('/api/v1/flowt/settings')->assertForbidden();
});

it('accepts payroll and an integer period start', function () {
    settingsLogin($this, flowtUser());
    $this->putJson('/api/v1/flowt/settings', ['period_start' => 'payroll'])->assertOk()->assertJsonPath('data.period_start', 'payroll');
    $this->putJson('/api/v1/flowt/settings', ['period_start' => 7])->assertOk()->assertJsonPath('data.period_start', 7);
});

it('requires authentication and marks all pin routes sensitive', function () {
    $this->getJson('/api/v1/flowt/settings')->assertUnauthorized();
    $routes = app('router')->getRoutes();
    foreach ([['PUT', 'api/v1/flowt/settings/pin'], ['DELETE', 'api/v1/flowt/settings/pin'], ['POST', 'api/v1/flowt/settings/pin/verify']] as [$method, $uri]) {
        $route = $routes->match(Request::create('/'.$uri, $method));
        expect($route->gatherMiddleware())->toContain('throttle:sensitive');
    }
});

it('does not expose a stored pin hash and audits pin changes without secrets', function () {
    $user = flowtUser();
    settingsLogin($this, $user);
    $response = $this->putJson('/api/v1/flowt/settings/pin', ['pin' => '1234'])->assertNoContent();
    $hash = FlowtSettings::query()->whereKey($user->id)->value('privacy_pin_hash');
    expect($hash)->not->toBe('1234')->and($response->getContent())->not->toContain($hash);
    $this->putJson('/api/v1/flowt/settings/pin', ['pin' => '5678', 'current_pin' => '1234'])->assertNoContent();
    $this->putJson('/api/v1/flowt/settings/pin', ['pin' => '0000'])->assertUnprocessable()->assertJsonValidationErrors('current_pin');
    $this->deleteJson('/api/v1/flowt/settings/pin', ['current_pin' => '5678'])->assertNoContent();
    expect(AuditEntry::query()->where('actor_user_id', $user->id)->get()->pluck('action')->all())->toContain('flowt.settings.pin_set', 'flowt.settings.pin_removed');
    expect(AuditEntry::query()->where('actor_user_id', $user->id)->get()->toJson())->not->toContain('1234', '5678', $hash);
});

it('keeps another account pin independent', function () {
    $one = flowtUser();
    $two = flowtUser();
    settingsLogin($this, $one);
    $this->putJson('/api/v1/flowt/settings/pin', ['pin' => '1234'])->assertNoContent();
    Auth::forgetGuards();
    settingsLogin($this, $two);
    $this->postJson('/api/v1/flowt/settings/pin/verify', ['pin' => '1234'])->assertStatus(409);
    expect(FlowtSettings::forUser($one->id)->privacy_pin_hash)->not->toBeNull();
});

it('validates pin format and requires the current pin to change or remove it', function (mixed $pin) {
    settingsLogin($this, flowtUser());
    $this->putJson('/api/v1/flowt/settings/pin', ['pin' => $pin])->assertUnprocessable()->assertJsonValidationErrors('pin');
})->with(['three digits' => '123', 'nine digits' => '123456789', 'letters' => 'abcd', 'json number' => 123456]);

it('verifies pins, counts failures through 422, locks after five and unlocks later', function () {
    $user = flowtUser();
    settingsLogin($this, $user);
    $this->postJson('/api/v1/flowt/settings/pin/verify', ['pin' => '1234'])->assertStatus(409);
    $this->putJson('/api/v1/flowt/settings/pin', ['pin' => '1234'])->assertNoContent();
    $this->postJson('/api/v1/flowt/settings/pin/verify', ['pin' => '9999'])->assertUnprocessable();
    expect(FlowtSettings::forUser($user->id)->failed_pin_attempts)->toBe(1);
    $this->postJson('/api/v1/flowt/settings/pin/verify', ['pin' => '1234'])->assertOk();
    expect(FlowtSettings::forUser($user->id)->failed_pin_attempts)->toBe(0);
    for ($i = 0; $i < 4; $i++) {
        $this->postJson('/api/v1/flowt/settings/pin/verify', ['pin' => '9999'])->assertUnprocessable();
    }
    $this->postJson('/api/v1/flowt/settings/pin/verify', ['pin' => '9999'])->assertStatus(423);
    $this->postJson('/api/v1/flowt/settings/pin/verify', ['pin' => '1234'])->assertStatus(423);
    expect(AuditEntry::query()->where('action', 'flowt.settings.pin_locked')->exists())->toBeTrue();
    $this->travel(6)->minutes();
    $this->postJson('/api/v1/flowt/settings/pin/verify', ['pin' => '1234'])->assertOk();
});

it('removes a forgotten pin without the current one only right after a Google reauthentication', function () {
    $user = flowtUser();
    settingsLogin($this, $user);
    $this->putJson('/api/v1/flowt/settings/pin', ['pin' => '1234'])->assertNoContent();

    $this->deleteJson('/api/v1/flowt/settings/pin')->assertUnprocessable()->assertJsonValidationErrors('current_pin');
    expect(FlowtSettings::forUser($user->id)->privacy_pin_hash)->not->toBeNull();

    $this->withSession(['auth.google_reauthenticated_at' => ['user_id' => $user->id, 'at' => now()->subMinutes(6)->getTimestamp()]])
        ->deleteJson('/api/v1/flowt/settings/pin')->assertUnprocessable();
    expect(FlowtSettings::forUser($user->id)->privacy_pin_hash)->not->toBeNull();

    $this->withSession(['auth.google_reauthenticated_at' => ['user_id' => $user->id, 'at' => now()->subMinutes(4)->getTimestamp()]])
        ->deleteJson('/api/v1/flowt/settings/pin')->assertNoContent();
    expect(FlowtSettings::forUser($user->id)->privacy_pin_hash)->toBeNull();
    $entry = AuditEntry::query()->where('action', 'flowt.settings.pin_removed')->sole();
    expect($entry->metadata)->toBe(['method' => 'google_reauth']);

    // La confirmación solo sirve una vez.
    $this->putJson('/api/v1/flowt/settings/pin', ['pin' => '4321'])->assertNoContent();
    $this->deleteJson('/api/v1/flowt/settings/pin')->assertUnprocessable();
    expect(FlowtSettings::forUser($user->id)->privacy_pin_hash)->not->toBeNull();
});

it('rejects a Google reauthentication from another account or a legacy session', function (bool $legacy) {
    $user = flowtUser();
    $other = flowtUser();
    settingsLogin($this, $user);
    $this->putJson('/api/v1/flowt/settings/pin', ['pin' => '1234'])->assertNoContent();

    $at = now()->getTimestamp();
    $this->withSession(['auth.google_reauthenticated_at' => $legacy ? $at : ['user_id' => $other->id, 'at' => $at]])
        ->deleteJson('/api/v1/flowt/settings/pin')->assertUnprocessable()
        ->assertJsonValidationErrors('current_pin')->assertSessionMissing('auth.google_reauthenticated_at');

    expect(FlowtSettings::forUser($user->id)->privacy_pin_hash)->not->toBeNull();
})->with(['otra cuenta' => [false], 'marca anterior sin titular' => [true]]);
