<?php

use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Platform\Audit\Models\AuditEntry;
use Platform\Identity\Enums\UserStatus;
use Platform\Identity\Models\UserIdentity;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withHeader('Origin', 'http://localhost:3000');
});

it('lists only the current account identities without exposing the subject or internal fields', function () {
    $first = UserFactory::new()->create();
    $second = UserFactory::new()->admin()->create();
    $linkedAt = now()->subDay();
    $lastUsedAt = now()->subHour();
    $first->identities()->create([
        'provider' => UserIdentity::PROVIDER_GOOGLE,
        'provider_subject' => 'first-private-subject',
        'provider_email' => 'first@example.test',
        'linked_at' => $linkedAt,
        'last_used_at' => $lastUsedAt,
    ]);
    $second->identities()->create([
        'provider' => UserIdentity::PROVIDER_GOOGLE,
        'provider_subject' => 'second-private-subject',
        'provider_email' => null,
        'linked_at' => $linkedAt,
    ]);

    Auth::forgetGuards();
    $response = $this->actingAs($first, 'web')->withSession(['session_version' => $first->session_version])
        ->getJson('/api/v1/account/identities?user_id='.$second->id)->assertOk()->assertExactJson([
            'data' => [[
                'provider' => 'google',
                'provider_email' => 'first@example.test',
                'linked_at' => $linkedAt->toIso8601String(),
                'last_used_at' => $lastUsedAt->toIso8601String(),
            ]],
        ]);
    expect($response->getContent())->not->toContain('provider_subject', 'first-private-subject', 'second-private-subject', 'user_id');

    Auth::forgetGuards();
    $this->actingAs($second, 'web')->withSession(['session_version' => $second->session_version])
        ->getJson('/api/v1/account/identities?user_id='.$first->id)->assertOk()->assertExactJson([
            'data' => [[
                'provider' => 'google',
                'provider_email' => null,
                'linked_at' => $linkedAt->toIso8601String(),
                'last_used_at' => null,
            ]],
        ]);
    expect(AuditEntry::count())->toBe(0);
});

it('lists an empty array when the account has no linked identities', function () {
    $user = UserFactory::new()->create();
    Auth::forgetGuards();

    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version])
        ->getJson('/api/v1/account/identities')->assertOk()->assertExactJson(['data' => []]);
});

it('unlinks only the current account identity and records one audit entry for repeated requests', function () {
    $user = UserFactory::new()->create();
    $other = UserFactory::new()->create();
    $identity = $user->identities()->create([
        'provider' => UserIdentity::PROVIDER_GOOGLE,
        'provider_subject' => 'own-private-subject',
        'provider_email' => 'own@example.test',
        'linked_at' => now(),
    ]);
    $otherIdentity = $other->identities()->create([
        'provider' => UserIdentity::PROVIDER_GOOGLE,
        'provider_subject' => 'other-private-subject',
        'linked_at' => now(),
    ]);
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version])
        ->deleteJson('/api/v1/account/identities/google', ['user_id' => $other->id])->assertNoContent();

    $this->deleteJson('/api/v1/account/identities/google')->assertNoContent();
    expect($identity->fresh())->toBeNull()->and($otherIdentity->fresh())->not->toBeNull();
    $entry = AuditEntry::sole();
    expect($entry->action)->toBe('identity.google.unlinked')->and($entry->actor_type)->toBe('user')
        ->and($entry->actor_user_id)->toBe($user->id)->and($entry->target_id)->toBe($user->id)
        ->and($entry->metadata)->toBe([]);

    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.google_linked', false);
});

it('keeps the identity intact when unlinking would leave the account without a login method', function () {
    $user = UserFactory::new()->withoutPassword()->create();
    $identity = $user->identities()->create([
        'provider' => UserIdentity::PROVIDER_GOOGLE,
        'provider_subject' => 'only-login-subject',
        'linked_at' => now(),
    ]);
    Auth::forgetGuards();

    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version])
        ->deleteJson('/api/v1/account/identities/google')->assertConflict()
        ->assertExactJson(['message' => 'Establece una contraseña antes de desvincular Google.']);

    expect($identity->fresh())->not->toBeNull()->and(AuditEntry::count())->toBe(0);
});

it('returns idempotent success without a password when there is no Google identity to remove', function () {
    $user = UserFactory::new()->withoutPassword()->create();
    Auth::forgetGuards();

    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version])
        ->deleteJson('/api/v1/account/identities/google')->assertNoContent();
    expect(AuditEntry::count())->toBe(0);
});

it('rejects anonymous identity requests', function (string $method, string $uri) {
    $this->call($method, $uri)->assertUnauthorized();
})->with([
    ['GET', '/api/v1/account/identities'],
    ['DELETE', '/api/v1/account/identities/google'],
]);

it('rejects inactive or revoked sessions before listing or unlinking identities', function (string $kind, string $method) {
    $user = UserFactory::new()->create();
    $identity = $user->identities()->create([
        'provider' => UserIdentity::PROVIDER_GOOGLE,
        'provider_subject' => 'protected-subject',
        'linked_at' => now(),
    ]);
    if ($kind === 'disabled') {
        $user->forceFill(['status' => UserStatus::DISABLED])->save();
    } elseif ($kind === 'deleted') {
        $user->delete();
    }
    Auth::forgetGuards();

    $this->actingAs($user, 'web')->withSession(['session_version' => $kind === 'revoked' ? $user->session_version + 1 : $user->session_version])
        ->call($method, '/api/v1/account/identities'.($method === 'DELETE' ? '/google' : ''))->assertUnauthorized();
    expect($identity->fresh())->not->toBeNull()->and(AuditEntry::count())->toBe(0);
})->with(['disabled', 'deleted', 'revoked'])->with(['GET', 'DELETE']);

it('limits unlinking to six requests per minute per account', function () {
    $user = UserFactory::new()->create();
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);

    for ($attempt = 0; $attempt < 6; $attempt++) {
        $this->deleteJson('/api/v1/account/identities/google')->assertNoContent();
    }
    $this->deleteJson('/api/v1/account/identities/google')->assertStatus(429)->assertHeader('Retry-After');

    $other = UserFactory::new()->create();
    Auth::forgetGuards();
    $this->actingAs($other, 'web')->withSession(['session_version' => $other->session_version])
        ->deleteJson('/api/v1/account/identities/google')->assertNoContent();
});
