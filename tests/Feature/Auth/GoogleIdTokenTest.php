<?php

use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Platform\Audit\Models\AuditEntry;
use Platform\Identity\Actions\VerifyGoogleIdToken;
use Platform\Identity\Models\User;
use Platform\Identity\Models\UserIdentity;

uses(RefreshDatabase::class);

function fakeTokenInfo(array $overrides = [], int $status = 200): void
{
    Http::fake([VerifyGoogleIdToken::TOKENINFO_URL.'*' => Http::response([
        'aud' => 'android-web-client', 'iss' => 'https://accounts.google.com', 'exp' => (string) (now()->getTimestamp() + 600),
        'iat' => (string) now()->getTimestamp(),
        'sub' => 'google-native-subject', 'email' => 'nativo@example.test', 'email_verified' => 'true', 'name' => 'Usuario',
        ...$overrides,
    ], $status)]);
}

function linkNativeGoogle(User $user, string $subject = 'google-native-subject'): void
{
    $user->identities()->create(['provider' => UserIdentity::PROVIDER_GOOGLE, 'provider_subject' => $subject,
        'provider_email' => 'nativo@example.test', 'linked_at' => now()->subDay()]);
}

beforeEach(function () {
    config(['services.google.client_id' => 'aether-web-client', 'services.google.id_token_audiences' => ['android-web-client', '']]);
    $this->withCredentials();
    $this->withHeader('Origin', 'http://localhost:3000');
});

it('signs in with a native ID token for a linked Google identity', function () {
    $user = UserFactory::new()->create();
    linkNativeGoogle($user);
    fakeTokenInfo(['iat' => (string) now()->subMinutes(6)->getTimestamp()]);

    $this->withSession(['auth.google_reauthenticated_at' => ['user_id' => $user->id, 'at' => now()->getTimestamp()]])
        ->postJson('/api/v1/auth/google/id-token', ['id_token' => 'token-nativo'])
        ->assertOk()->assertJson(['action' => 'login'])->assertSessionMissing('auth.google_reauthenticated_at');
    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.id', $user->id);
    Http::assertSent(fn ($request) => str_starts_with($request->url(), VerifyGoogleIdToken::TOKENINFO_URL) && $request['id_token'] === 'token-nativo');
});

it('rejects tokens for other clients, expired, unverified or from other issuers', function (array $claims, string $code) {
    linkNativeGoogle(UserFactory::new()->create());
    fakeTokenInfo($claims);

    $this->postJson('/api/v1/auth/google/id-token', ['id_token' => 't'])->assertUnprocessable()->assertJsonPath('code', $code);
    expect(Auth::guard('web')->check())->toBeFalse();
})->with([
    'other audience' => [['aud' => 'someone-else'], 'provider_error'],
    'expired' => [['exp' => (string) (now()->getTimestamp() - 1)], 'provider_error'],
    'other issuer' => [['iss' => 'https://evil.example.test'], 'provider_error'],
    'unverified' => [['email_verified' => 'false'], 'email_not_verified'],
]);

it('treats an invalid token and an unknown subject as safe errors', function (int $status, string $subject, string $code) {
    linkNativeGoogle(UserFactory::new()->create());
    fakeTokenInfo(['sub' => $subject], $status);

    $this->postJson('/api/v1/auth/google/id-token', ['id_token' => 't'])->assertUnprocessable()->assertJsonPath('code', $code);
})->with([
    'rejected by Google' => [400, 'google-native-subject', 'provider_error'],
    'not linked' => [200, 'unknown-subject', 'not_allowed'],
]);

it('reauthenticates the session owner natively', function (string $subject, int $status) {
    $this->freezeTime();
    $user = UserFactory::new()->create();
    linkNativeGoogle($user);
    fakeTokenInfo(['sub' => $subject]);
    Auth::forgetGuards();

    $response = $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version])
        ->postJson('/api/v1/auth/google/id-token', ['id_token' => 't', 'intent' => 'reauth'])->assertStatus($status);

    if ($status === 200) {
        $response->assertJson(['action' => 'reauthenticated'])
            ->assertSessionHas('auth.google_reauthenticated_at', ['user_id' => $user->id, 'at' => now()->getTimestamp()]);
        expect(AuditEntry::query()->where('action', 'identity.google.reauthenticated')->exists())->toBeTrue();
    } else {
        $response->assertJsonPath('code', 'reauth_mismatch')->assertSessionMissing('auth.google_reauthenticated_at');
    }
})->with([
    'same identity' => ['google-native-subject', 200],
    'other account' => ['other-subject', 422],
]);

it('rejects native reauthentication when the token issuance is not recent', function (string $kind) {
    $user = UserFactory::new()->create();
    linkNativeGoogle($user);
    fakeTokenInfo(['iat' => match ($kind) {
        'antiguo' => (string) now()->subSeconds(301)->getTimestamp(),
        'futuro' => (string) now()->addMinutes(2)->getTimestamp(),
        'ausente' => null,
        'inválido' => 'no-es-un-instante',
    }]);

    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version])
        ->postJson('/api/v1/auth/google/id-token', ['id_token' => 'token-nativo', 'intent' => 'reauth'])
        ->assertUnprocessable()->assertJsonPath('code', 'provider_error')->assertSessionMissing('auth.google_reauthenticated_at');

    expect(AuditEntry::query()->where('action', 'identity.google.reauthenticated')->exists())->toBeFalse();
})->with(['antiguo', 'futuro', 'ausente', 'inválido']);

it('accepts a reauthentication token issued slightly in the future (clock skew)', function () {
    $user = UserFactory::new()->create();
    linkNativeGoogle($user);
    fakeTokenInfo(['iat' => (string) now()->addSeconds(30)->getTimestamp()]);

    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version])
        ->postJson('/api/v1/auth/google/id-token', ['id_token' => 'token-desfasado', 'intent' => 'reauth'])
        ->assertOk()->assertJson(['action' => 'reauthenticated']);
});

it('rejects reuse of a native ID token for reauthentication', function () {
    $this->freezeTime();
    $user = UserFactory::new()->create();
    linkNativeGoogle($user);
    fakeTokenInfo();

    $payload = ['id_token' => 'token-nativo', 'intent' => 'reauth'];
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version])
        ->postJson('/api/v1/auth/google/id-token', $payload)->assertOk()->assertJson(['action' => 'reauthenticated']);

    $this->postJson('/api/v1/auth/google/id-token', $payload)
        ->assertUnprocessable()->assertJsonPath('code', 'provider_error');

    expect(AuditEntry::query()->where('action', 'identity.google.reauthenticated')->count())->toBe(1);
});

it('requires a session for native reauthentication and Google configuration for everything', function () {
    fakeTokenInfo();
    $this->postJson('/api/v1/auth/google/id-token', ['id_token' => 't', 'intent' => 'reauth'])->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
    config(['services.google.client_id' => null, 'services.google.id_token_audiences' => []]);
    $this->postJson('/api/v1/auth/google/id-token', ['id_token' => 't'])->assertStatus(503)->assertJsonPath('code', 'not_configured');
    $this->postJson('/api/v1/auth/google/id-token', ['intent' => 'link'])->assertUnprocessable()->assertJsonValidationErrors(['id_token', 'intent']);
    Http::assertNothingSent();
});
