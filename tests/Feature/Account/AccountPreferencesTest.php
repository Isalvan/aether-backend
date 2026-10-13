<?php

use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Platform\Accounts\Models\UserPreference;

uses(RefreshDatabase::class);

function authenticatePreferenceUser($test, $user): void
{
    Auth::forgetGuards();
    $test->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
}

it('returns defaults without storing a preference row and exposes them from auth me', function () {
    $user = UserFactory::new()->create();
    authenticatePreferenceUser($this, $user);

    $defaults = ['locale' => 'es-ES', 'timezone' => 'Europe/Madrid', 'theme' => 'system'];
    $this->getJson('/api/v1/account/preferences')->assertOk()->assertJsonPath('data', $defaults);
    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.preferences', $defaults);
    expect(UserPreference::query()->whereKey($user->id)->exists())->toBeFalse();
});

it('updates preferences partially while preserving current values and isolating another user', function () {
    $user = UserFactory::new()->create();
    $other = UserFactory::new()->create();
    UserPreference::query()->create(['user_id' => $other->id, 'locale' => 'en-US', 'timezone' => 'UTC', 'theme' => 'dark', 'updated_at' => now()]);
    authenticatePreferenceUser($this, $user);

    $this->putJson('/api/v1/account/preferences', ['locale' => 'en-US', 'user_id' => $other->id, 'email' => 'x@example.com'])
        ->assertOk()->assertJsonPath('data.locale', 'en-US')->assertJsonPath('data.timezone', 'Europe/Madrid')->assertJsonPath('data.theme', 'system');
    $this->putJson('/api/v1/account/preferences', ['timezone' => 'UTC'])->assertOk()
        ->assertJsonPath('data.locale', 'en-US')->assertJsonPath('data.timezone', 'UTC')->assertJsonPath('data.theme', 'system');

    expect(UserPreference::forUser($other->id)->only(['locale', 'timezone', 'theme']))
        ->toEqual(['locale' => 'en-US', 'timezone' => 'UTC', 'theme' => 'dark'])
        ->and($other->fresh()->email)->not->toBe('x@example.com');
});

it('rejects invalid preferences by field', function (array $body, string $field) {
    $user = UserFactory::new()->create();
    authenticatePreferenceUser($this, $user);

    $this->putJson('/api/v1/account/preferences', $body)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'zona inexistente' => [['timezone' => 'Mars/Olympus'], 'timezone'],
    'idioma no admitido' => [['locale' => 'fr-FR'], 'locale'],
    'tema inválido' => [['theme' => 'blue'], 'theme'],
    'cuerpo vacío' => [[], 'preferences'],
    'solo campos ignorados' => [['user_id' => 'x', 'email' => 'x@example.com'], 'preferences'],
]);

it('requires authentication for preference endpoints', function (string $method, string $url, array $body) {
    $this->json($method, $url, $body)->assertUnauthorized();
})->with([
    ['GET', '/api/v1/account/preferences', []],
    ['PUT', '/api/v1/account/preferences', ['theme' => 'dark']],
]);
