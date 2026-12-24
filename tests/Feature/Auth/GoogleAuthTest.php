<?php

use Database\Factories\ApplicationFactory;
use Database\Factories\InvitationFactory;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as GoogleUser;
use Platform\Applications\Enums\ApplicationStatus;
use Platform\Audit\Models\AuditEntry;
use Platform\Identity\Enums\UserStatus;
use Platform\Identity\Http\Controllers\GoogleAuthController;
use Platform\Identity\Models\User;
use Platform\Identity\Models\UserIdentity;

uses(RefreshDatabase::class);

function googleAuthProfile(string $subject = 'google-subject-test', string $email = 'google@example.test', ?bool $verified = true): GoogleUser
{
    $profile = new GoogleUser;
    $profile->id = $subject;
    $profile->email = $email;
    $profile->name = 'Usuario Google';
    $profile->user = $verified === null ? [] : ['email_verified' => $verified];

    return $profile;
}

function mockGoogleAuthProfile(GoogleUser $profile, bool $withRedirect = false): void
{
    $provider = Mockery::mock(GoogleProvider::class);
    if ($withRedirect) {
        $provider->shouldReceive('scopes')->once()->with(['openid', 'email', 'profile'])->andReturnSelf();
        $provider->shouldReceive('redirect')->once()->andReturn(redirect()->away('https://accounts.google.com/o/oauth2/auth?state=testing-oauth-state'));
    }
    $provider->shouldReceive('user')->once()->andReturn($profile);
    Socialite::shouldReceive('driver')->with('google')->times($withRedirect ? 2 : 1)->andReturn($provider);
}

function googleAuthIdentity(User $user, string $subject = 'google-subject-test'): UserIdentity
{
    return $user->identities()->create([
        'provider' => UserIdentity::PROVIDER_GOOGLE,
        'provider_subject' => $subject,
        'provider_email' => 'google@example.test',
        'linked_at' => now()->subDay(),
    ]);
}

beforeEach(function () {
    config([
        'services.google.client_id' => 'testing-client',
        'platform.auth.google_return_url' => '/console',
    ]);
    $this->withCredentials();
    $this->withHeader('Origin', 'http://localhost:3000');
});

it('redirects to Google with scopes, session state and the intended flow', function (string $intent) {
    $provider = Mockery::mock(GoogleProvider::class);
    $provider->shouldReceive('scopes')->once()->with(['openid', 'email', 'profile'])->andReturnSelf();
    $provider->shouldReceive('redirect')->once()->andReturnUsing(function () {
        session()->put('state', 'testing-oauth-state');

        return redirect()->away('https://accounts.google.com/o/oauth2/auth?state=testing-oauth-state');
    });
    Socialite::shouldReceive('driver')->with('google')->once()->andReturn($provider);

    $token = str_repeat('i', 64);
    if ($intent === 'link') {
        $user = UserFactory::new()->create();
        Auth::forgetGuards();
        $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    }

    $query = $intent === 'login' ? '' : '?intent='.$intent;
    $this->postJson('/api/v1/auth/google/invitation', ['invitation_token' => $token])->assertNoContent();

    $response = $this->get('/api/v1/auth/google/redirect'.$query)
        ->assertRedirect('https://accounts.google.com/o/oauth2/auth?state=testing-oauth-state')
        ->assertSessionHas('google.intent', $intent)
        ->assertSessionHas('state', 'testing-oauth-state');

    expect($response->headers->get('Location'))->not->toContain($token, 'invitation_token');

    if ($intent === 'register') {
        $response->assertSessionHas('google.invitation_token', $token);
    } else {
        $response->assertSessionMissing('google.invitation_token');
    }
    if ($intent === 'link') {
        $response->assertSessionHas('google.link_user_id', $user->id);
    }
})->with(['login', 'register', 'link']);

it('discards a stored invitation when switching from registration to login or linking', function (string $intent) {
    if ($intent === 'link') {
        $user = UserFactory::new()->create();
        Auth::forgetGuards();
        $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    }
    Socialite::shouldReceive('driver')->with('google')->twice()->andReturnUsing(function () {
        return new GoogleProvider(request(), 'testing-client', 'testing-secret', 'http://localhost/callback');
    });
    $token = str_repeat('i', 64);
    $this->postJson('/api/v1/auth/google/invitation', ['invitation_token' => $token])->assertNoContent();
    $registration = $this->get('/api/v1/auth/google/redirect?intent=register')
        ->assertRedirect()->assertSessionHas('google.invitation_token', $token);
    $nextFlow = $this->get('/api/v1/auth/google/redirect?intent='.$intent)
        ->assertRedirect()->assertSessionHas('google.intent', $intent)->assertSessionMissing('google.invitation_token');

    expect($registration->headers->get('Location'))->toStartWith('https://accounts.google.com/')
        ->not->toContain($token, 'invitation_token')
        ->and($nextFlow->headers->get('Location'))->not->toContain($token, 'invitation_token');
    $this->get('/api/v1/auth/google/redirect?intent=register')
        ->assertRedirect('/console?google=error&code=not_allowed')->assertSessionMissing('google');
})->with(['login', 'link']);

it('rejects an invalid intent before calling Google', function () {
    Socialite::shouldReceive('driver')->never();
    $this->getJson('/api/v1/auth/google/redirect?intent=unknown')->assertUnprocessable()->assertJsonValidationErrors('intent');
});

it('rejects invitation tokens in the redirect query even when empty', function (string $intent, string $token) {
    Socialite::shouldReceive('driver')->never();
    $this->getJson('/api/v1/auth/google/redirect?intent='.$intent.'&invitation_token='.$token)
        ->assertUnprocessable()->assertJsonValidationErrors('invitation_token')
        ->assertJsonPath('errors.invitation_token.0', 'El token de invitación debe enviarse en el cuerpo de POST /api/v1/auth/google/invitation.');
})->with(['login', 'register', 'link'])->with(['', 'short', str_repeat('i', 64)]);

it('returns not_allowed when starting registration without a stored invitation', function () {
    Socialite::shouldReceive('driver')->never();
    $this->get('/api/v1/auth/google/redirect?intent=register')
        ->assertRedirect('/console?google=error&code=not_allowed')->assertSessionMissing('google');
});

it('stores and replaces invitations without checking their existence or Google configuration', function (bool $configured, int $length) {
    config(['services.google.client_id' => $configured ? 'testing-client' : '']);
    Socialite::shouldReceive('driver')->never();
    $token = str_repeat('x', $length);
    $this->withSession(['google' => ['invitation_token' => str_repeat('i', 64)]])
        ->postJson('/api/v1/auth/google/invitation', ['invitation_token' => $token])
        ->assertNoContent()->assertSessionHas('google.invitation_token', $token);
    expect(User::count())->toBe(0)->and(UserIdentity::count())->toBe(0)->and(AuditEntry::count())->toBe(0);
})->with([true, false])->with([32, 255]);

it('validates invitation tokens in the POST body', function (array $body) {
    Socialite::shouldReceive('driver')->never();
    $this->postJson('/api/v1/auth/google/invitation', $body)
        ->assertUnprocessable()->assertJsonValidationErrors('invitation_token')->assertSessionMissing('google.invitation_token');
})->with([
    [[]],
    [['invitation_token' => null]],
    [['invitation_token' => 123]],
    [['invitation_token' => ['invalid']]],
    [['invitation_token' => str_repeat('i', 31)]],
    [['invitation_token' => str_repeat('i', 256)]],
]);

it('does not accept an invitation from the POST query instead of its body', function () {
    Socialite::shouldReceive('driver')->never();
    $this->postJson('/api/v1/auth/google/invitation?invitation_token='.str_repeat('i', 64), [])
        ->assertUnprocessable()->assertJsonValidationErrors('invitation_token')->assertSessionMissing('google.invitation_token');
});

it('returns unauthenticated for linking without a valid account session', function (string $kind) {
    Socialite::shouldReceive('driver')->never();
    if ($kind !== 'anonymous') {
        $user = UserFactory::new()->create();
        if ($kind === 'disabled') {
            $user->forceFill(['status' => UserStatus::DISABLED])->save();
        }
        Auth::forgetGuards();
        $this->actingAs($user, 'web')->withSession([
            'session_version' => $kind === 'stale' ? $user->session_version + 1 : $user->session_version,
        ]);
    }

    $this->get('/api/v1/auth/google/redirect?intent=link')
        ->assertRedirect('/console?google=error&code=unauthenticated');
    $this->assertGuest('web');
})->with(['anonymous', 'disabled', 'stale']);

it('returns not_configured on both routes without calling the provider', function (string $route) {
    config(['services.google.client_id' => '']);
    Socialite::shouldReceive('driver')->never();
    $response = $this->withSession(['google' => ['intent' => 'register', 'invitation_token' => str_repeat('i', 64)], 'state' => 'old-state'])
        ->get('/api/v1/auth/google/'.$route)
        ->assertRedirect('/console?google=error&code=not_configured');

    $response->assertSessionMissing('google.invitation_token')->assertSessionMissing('state');
})->with(['redirect', 'callback']);

it('logs in by subject, rotates the session and exposes the linked identity in me', function () {
    $user = UserFactory::new()->create(['email' => 'different@example.test']);
    $user->forceFill(['session_version' => 3])->save();
    $identity = googleAuthIdentity($user);
    mockGoogleAuthProfile(googleAuthProfile());

    $this->withSession([
        'google' => ['intent' => 'login'],
        'auth.google_reauthenticated_at' => ['user_id' => $user->id, 'at' => now()->getTimestamp()],
    ]);
    $previousSession = session()->getId();
    $this->get('/api/v1/auth/google/callback?state=testing-state&code=testing-code')
        ->assertRedirect('/console?google=ok&action=login')
        ->assertSessionHas('session_version', 3)
        ->assertSessionMissing('google')
        ->assertSessionMissing('auth.google_reauthenticated_at');

    $this->assertAuthenticatedAs($user, 'web');
    expect(session()->getId())->not->toBe($previousSession)
        ->and($user->fresh()->last_login_at)->not->toBeNull()
        ->and($identity->fresh()->last_used_at)->not->toBeNull()
        ->and(AuditEntry::count())->toBe(0);

    $this->withCookie(config('session.cookie'), session()->getId());
    Auth::forgetGuards();
    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.google_linked', true);
});

it('rejects a linked account that is not active without updating access timestamps', function (string $status) {
    $user = UserFactory::new()->create();
    $identity = googleAuthIdentity($user);
    if ($status === 'soft-deleted') {
        $user->delete();
    } else {
        $user->forceFill(['status' => UserStatus::from($status)])->save();
    }
    mockGoogleAuthProfile(googleAuthProfile());

    $this->withSession(['google' => ['intent' => 'login']])->get('/api/v1/auth/google/callback')
        ->assertRedirect('/console?google=error&code=not_allowed')->assertSessionMissing('session_version');
    $this->assertGuest('web');
    expect($identity->fresh()->last_used_at)->toBeNull()
        ->and(User::withTrashed()->findOrFail($user->id)->last_login_at)->toBeNull();
})->with(['disabled', 'deleted', 'soft-deleted']);

it('never automatically links an unknown subject to an existing account with the same email', function () {
    $user = UserFactory::new()->create(['email' => 'google@example.test']);
    mockGoogleAuthProfile(googleAuthProfile());

    $this->withSession(['google' => ['intent' => 'login']])->get('/api/v1/auth/google/callback')
        ->assertRedirect('/console?google=error&code=not_allowed');

    $this->assertGuest('web');
    expect($user->identities()->count())->toBe(0)->and(User::count())->toBe(1)->and(AuditEntry::count())->toBe(0);
});

it('registers an invited verified Google account atomically without a password', function () {
    $token = str_repeat('i', 64);
    $invitation = InvitationFactory::new()->create(['email' => 'google@example.test', 'token_hash' => hash('sha256', $token)]);
    mockGoogleAuthProfile(googleAuthProfile(email: 'GOOGLE@EXAMPLE.TEST'), withRedirect: true);

    $this->postJson('/api/v1/auth/google/invitation', ['invitation_token' => $token])->assertNoContent();
    $redirect = $this->get('/api/v1/auth/google/redirect?intent=register')->assertRedirect();
    expect($redirect->headers->get('Location'))->not->toContain($token, 'invitation_token');
    $callback = $this->get('/api/v1/auth/google/callback')
        ->assertRedirect('/console?google=ok&action=registered')
        ->assertSessionHas('session_version', 0)->assertSessionMissing('google.invitation_token');
    expect($callback->headers->get('Location'))->not->toContain($token, 'invitation_token');

    $user = User::where('email', 'google@example.test')->firstOrFail();
    $this->assertAuthenticatedAs($user, 'web');
    expect($user->password)->toBeNull()
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->status->value)->toBe('active')
        ->and($user->role->value)->toBe('user')
        ->and($user->identities()->firstOrFail()->provider_subject)->toBe('google-subject-test')
        ->and($invitation->fresh()->accepted_by_user_id)->toBe($user->id)
        ->and($invitation->fresh()->accepted_at)->not->toBeNull();

    $entries = AuditEntry::all();
    expect($entries->pluck('action')->all())->toEqualCanonicalizing(['identity.google.linked', 'identity.user.registered_with_google']);
    foreach ($entries as $entry) {
        expect($entry->actor_user_id)->toBe($user->id)->and($entry->target_id)->toBe($user->id)
            ->and($entry->actor_type)->toBe('user')->and($entry->metadata)->toBe([]);
    }
});

it('rejects invalid invitations without creating accounts or identities', function (string $kind) {
    $token = str_repeat('i', 64);
    $invitation = InvitationFactory::new()->create(['email' => 'google@example.test', 'token_hash' => hash('sha256', $token)]);
    $updates = match ($kind) {
        'other-email' => ['email' => 'another@example.test'],
        'expired' => ['expires_at' => now()->subMinute()],
        'revoked' => ['revoked_at' => now()],
        'used' => ['accepted_at' => now()],
        default => [],
    };
    $invitation->forceFill($updates)->save();
    if ($kind === 'unknown-token') {
        $token = str_repeat('x', 64);
    }
    mockGoogleAuthProfile(googleAuthProfile(), withRedirect: true);

    $this->postJson('/api/v1/auth/google/invitation', ['invitation_token' => $token])->assertNoContent();
    $redirect = $this->get('/api/v1/auth/google/redirect?intent=register')->assertRedirect();
    expect($redirect->headers->get('Location'))->not->toContain($token, 'invitation_token');
    $callback = $this->get('/api/v1/auth/google/callback')
        ->assertRedirect('/console?google=error&code=not_allowed')->assertSessionMissing('google.invitation_token');
    expect($callback->headers->get('Location'))->not->toContain($token, 'invitation_token');

    $this->assertGuest('web');
    expect(User::count())->toBe(0)->and(UserIdentity::count())->toBe(0)->and(AuditEntry::count())->toBe(0);
    expect($invitation->fresh()->accepted_at?->toIso8601String())->toBe($invitation->accepted_at?->toIso8601String());
})->with(['other-email', 'expired', 'revoked', 'used', 'unknown-token']);

it('rejects registration when its invitation token is absent from the session', function () {
    mockGoogleAuthProfile(googleAuthProfile());

    $this->withSession(['google' => ['intent' => 'register']])->get('/api/v1/auth/google/callback')
        ->assertRedirect('/console?google=error&code=not_allowed')->assertSessionMissing('google');
    $this->assertGuest('web');
    expect(User::count())->toBe(0)->and(UserIdentity::count())->toBe(0);
});

it('rejects registration when a non-deleted account already uses the email', function (string $status) {
    $user = UserFactory::new()->create(['email' => 'google@example.test', 'status' => UserStatus::from($status)]);
    $token = str_repeat('i', 64);
    $invitation = InvitationFactory::new()->create(['email' => $user->email, 'token_hash' => hash('sha256', $token)]);
    mockGoogleAuthProfile(googleAuthProfile(), withRedirect: true);

    $this->postJson('/api/v1/auth/google/invitation', ['invitation_token' => $token])->assertNoContent();
    $this->get('/api/v1/auth/google/redirect?intent=register')->assertRedirect();
    $this->get('/api/v1/auth/google/callback')->assertRedirect('/console?google=error&code=not_allowed');

    expect(User::count())->toBe(1)->and(UserIdentity::count())->toBe(0)->and($invitation->fresh()->isPending())->toBeTrue();
    $this->assertGuest('web');
})->with(['active', 'disabled', 'deleted']);

it('allows invited registration to reuse a soft-deleted email', function () {
    $old = UserFactory::new()->create(['email' => 'google@example.test']);
    $old->delete();
    $token = str_repeat('i', 64);
    InvitationFactory::new()->create(['email' => $old->email, 'token_hash' => hash('sha256', $token)]);
    mockGoogleAuthProfile(googleAuthProfile(), withRedirect: true);

    $this->postJson('/api/v1/auth/google/invitation', ['invitation_token' => $token])->assertNoContent();
    $this->get('/api/v1/auth/google/redirect?intent=register')->assertRedirect();
    $this->get('/api/v1/auth/google/callback')->assertRedirect('/console?google=ok&action=registered');

    expect(User::where('email', $old->email)->firstOrFail()->id)->not->toBe($old->id)
        ->and($old->identities()->count())->toBe(0);
});

it('requires a verified raw Google email for every intent', function (string $intent, ?bool $verified) {
    $user = UserFactory::new()->create();
    $token = str_repeat('i', 64);
    $invitation = InvitationFactory::new()->create(['email' => 'google@example.test', 'token_hash' => hash('sha256', $token)]);
    if ($intent === 'login') {
        googleAuthIdentity($user);
    }
    if ($intent === 'link') {
        Auth::forgetGuards();
        $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    }
    mockGoogleAuthProfile(googleAuthProfile(verified: $verified), withRedirect: $intent === 'register');

    if ($intent === 'register') {
        $this->postJson('/api/v1/auth/google/invitation', ['invitation_token' => $token])->assertNoContent();
        $this->get('/api/v1/auth/google/redirect?intent=register')->assertRedirect();
    } else {
        $this->withSession(['google' => ['intent' => $intent, 'link_user_id' => $user->id]]);
    }
    $this->get('/api/v1/auth/google/callback')
        ->assertRedirect('/console?google=error&code=email_not_verified')->assertSessionMissing('google.invitation_token');

    expect(User::count())->toBe(1)->and($invitation->fresh()->isPending())->toBeTrue()->and(AuditEntry::count())->toBe(0);
})->with(['login', 'register', 'link'])->with([false, null]);

it('logs in an already linked subject even with registration intent', function () {
    $user = UserFactory::new()->create();
    googleAuthIdentity($user);
    mockGoogleAuthProfile(googleAuthProfile(), withRedirect: true);

    $this->postJson('/api/v1/auth/google/invitation', ['invitation_token' => str_repeat('i', 64)])->assertNoContent();
    $this->get('/api/v1/auth/google/redirect?intent=register')->assertRedirect();
    $this->get('/api/v1/auth/google/callback')->assertRedirect('/console?google=ok&action=login')
        ->assertSessionMissing('google.invitation_token');
    $this->assertAuthenticatedAs($user, 'web');
    expect(User::count())->toBe(1);
});

it('links Google to the current account without requiring matching emails and audits it', function () {
    $user = UserFactory::new()->create(['email' => 'local@example.test']);
    mockGoogleAuthProfile(googleAuthProfile());
    Auth::forgetGuards();

    $this->actingAs($user, 'web')->withSession([
        'session_version' => $user->session_version,
        'google' => ['intent' => 'link', 'link_user_id' => $user->id],
    ])->get('/api/v1/auth/google/callback')->assertRedirect('/console?google=ok&action=linked');

    $identity = $user->identities()->firstOrFail();
    expect($identity->provider_subject)->toBe('google-subject-test')->and($identity->provider_email)->toBe('google@example.test');
    $entry = AuditEntry::sole();
    expect($entry->action)->toBe('identity.google.linked')->and($entry->actor_user_id)->toBe($user->id)
        ->and($entry->target_id)->toBe($user->id)->and($entry->metadata)->toBe([]);
});

it('rejects linking a subject owned elsewhere or a second Google identity', function (string $kind) {
    $user = UserFactory::new()->create();
    $owner = $kind === 'other-account' ? UserFactory::new()->create() : $user;
    googleAuthIdentity($owner, $kind === 'second-identity' ? 'existing-other-subject' : 'google-subject-test');
    mockGoogleAuthProfile(googleAuthProfile());
    Auth::forgetGuards();

    $this->actingAs($user, 'web')->withSession([
        'session_version' => $user->session_version,
        'google' => ['intent' => 'link', 'link_user_id' => $user->id],
    ])->get('/api/v1/auth/google/callback')->assertRedirect('/console?google=error&code=already_linked');

    $this->assertAuthenticatedAs($user, 'web');
    expect(UserIdentity::count())->toBe(1)->and(AuditEntry::count())->toBe(0);
})->with(['other-account', 'second-identity', 'same-identity']);

it('rejects callback linking without the original valid session', function (string $kind) {
    $user = UserFactory::new()->create();
    if ($kind !== 'anonymous') {
        Auth::forgetGuards();
        $this->actingAs($user, 'web')->withSession([
            'session_version' => $kind === 'stale' ? $user->session_version + 1 : $user->session_version,
        ]);
    }
    mockGoogleAuthProfile(googleAuthProfile());

    $this->withSession(['google' => ['intent' => 'link', 'link_user_id' => $kind === 'switched-user' ? 'another-user-id' : $user->id]])
        ->get('/api/v1/auth/google/callback')->assertRedirect('/console?google=error&code=unauthenticated');

    expect(UserIdentity::count())->toBe(0)->and(AuditEntry::count())->toBe(0);
})->with(['anonymous', 'stale', 'switched-user']);

it('turns provider exceptions including invalid state into a safe redirect and clears the invitation', function (string $kind) {
    $provider = Mockery::mock(GoogleProvider::class);
    $provider->shouldReceive('user')->once()->andThrow($kind === 'state' ? new InvalidStateException : new RuntimeException('Error del proveedor'));
    Socialite::shouldReceive('driver')->with('google')->once()->andReturn($provider);

    $this->withSession(['google' => ['intent' => 'register', 'invitation_token' => str_repeat('i', 64)], 'state' => 'old-state'])
        ->get('/api/v1/auth/google/callback?state=invalid')
        ->assertRedirect('/console?google=error&code=provider_error')
        ->assertSessionMissing('google.invitation_token')->assertSessionMissing('state');
    $this->assertGuest('web');
    expect(User::count())->toBe(0)->and(UserIdentity::count())->toBe(0);
})->with(['provider', 'state']);

it('uses the real stateful Socialite validation to reject a mismatched state without network access', function () {
    Socialite::shouldReceive('driver')->with('google')->once()->andReturnUsing(function () {
        $provider = Mockery::mock(GoogleProvider::class, [request(), 'testing-client', 'testing-secret', 'http://localhost/callback'])
            ->makePartial()->shouldAllowMockingProtectedMethods();
        $provider->shouldReceive('getAccessTokenResponse')->never();

        return $provider;
    });

    $this->withSession(['google' => ['intent' => 'login'], 'state' => 'expected-state'])
        ->get('/api/v1/auth/google/callback?state=wrong-state&code=testing-code')
        ->assertRedirect('/console?google=error&code=provider_error')->assertSessionMissing('state');
    $this->assertGuest('web');
});

it('handles cancellation or missing flow context without calling the provider', function (string $kind) {
    Socialite::shouldReceive('driver')->never();
    if ($kind === 'cancelled') {
        $this->withSession(['google' => ['intent' => 'register', 'invitation_token' => str_repeat('i', 64)]]);
    }

    $this->get('/api/v1/auth/google/callback'.($kind === 'cancelled' ? '?error=access_denied' : ''))
        ->assertRedirect('/console?google=error&code=provider_error')->assertSessionMissing('google.invitation_token');
})->with(['cancelled', 'missing-context']);

it('handles a provider failure during redirect without retaining OAuth context', function () {
    $provider = Mockery::mock(GoogleProvider::class);
    $provider->shouldReceive('scopes')->once()->andReturnSelf();
    $provider->shouldReceive('redirect')->once()->andThrow(new RuntimeException('Error del proveedor'));
    Socialite::shouldReceive('driver')->with('google')->once()->andReturn($provider);

    $this->postJson('/api/v1/auth/google/invitation', ['invitation_token' => str_repeat('i', 64)])->assertNoContent();
    $this->get('/api/v1/auth/google/redirect?intent=register')
        ->assertRedirect('/console?google=error&code=provider_error')->assertSessionMissing('google');
});

it('uses only the configured return destination and includes no personal data', function (bool $success) {
    config(['platform.auth.google_return_url' => 'https://frontend.example.test/console?view=account&google=old&code=old#account']);
    $profile = googleAuthProfile();
    if ($success) {
        googleAuthIdentity(UserFactory::new()->create());
    }
    mockGoogleAuthProfile($profile);

    $response = $this->withSession(['google' => ['intent' => 'login']])
        ->get('/api/v1/auth/google/callback?return_url=https://evil.example.test&action=injected&code=injected');
    $response->assertRedirect('https://frontend.example.test/console?view=account&google='.($success ? 'ok&action=login' : 'error&code=not_allowed').'#account');
    $location = $response->headers->get('Location');
    expect($location)->not->toContain($profile->email, $profile->id, $profile->name, 'evil.example.test', 'injected');
})->with([true, false]);

it('rejects incomplete or invalid verified Google profiles without creating identities', function (string $subject, string $email) {
    mockGoogleAuthProfile(googleAuthProfile($subject, $email));

    $this->withSession(['google' => ['intent' => 'login']])->get('/api/v1/auth/google/callback')
        ->assertRedirect('/console?google=error&code=provider_error')->assertSessionMissing('google');
    expect(User::count())->toBe(0)->and(UserIdentity::count())->toBe(0);
})->with([
    ['', 'google@example.test'],
    ['google-subject-test', 'invalid-email'],
]);

it('confirms reauthentication only for the Google identity linked to the session account', function (string $kind) {
    $this->freezeTime();
    $user = UserFactory::new()->create();
    if ($kind !== 'unlinked') {
        googleAuthIdentity($user, $kind === 'other-subject' ? 'another-subject' : 'google-subject-test');
    }
    mockGoogleAuthProfile(googleAuthProfile());
    Auth::forgetGuards();

    $response = $this->actingAs($user, 'web')->withSession([
        'session_version' => $user->session_version,
        'google' => ['intent' => 'reauth', 'link_user_id' => $user->id],
    ])->get('/api/v1/auth/google/callback');

    if ($kind === 'linked') {
        $response->assertRedirect('/console?google=ok&action=reauthenticated')
            ->assertSessionHas('auth.google_reauthenticated_at', ['user_id' => $user->id, 'at' => now()->getTimestamp()]);
        expect(AuditEntry::sole()->action)->toBe('identity.google.reauthenticated');
    } else {
        $response->assertRedirect('/console?google=error&code=reauth_mismatch')->assertSessionMissing('auth.google_reauthenticated_at');
        expect(AuditEntry::query()->count())->toBe(0);
    }
    expect($user->identities()->count())->toBe($kind === 'unlinked' ? 0 : 1);
})->with(['linked', 'other-subject', 'unlinked']);

it('requires an account session to start reauthentication', function () {
    Socialite::shouldReceive('driver')->never();
    $this->get('/api/v1/auth/google/redirect?intent=reauth')->assertRedirect('/console?google=error&code=unauthenticated');
});

it('returns to an allowed frontend URL and ignores any other requested destination', function (string $requested, string $expected) {
    config(['platform.auth.google_return_urls' => ['http://localhost:5173/', ' https://zenith.example.test/app ', '']]);
    $provider = Mockery::mock(GoogleProvider::class);
    $provider->shouldReceive('scopes')->once()->andReturnSelf();
    $provider->shouldReceive('redirect')->once()->andReturn(redirect()->away('https://accounts.google.com/o/oauth2/auth?state=s'));
    $provider->shouldReceive('user')->once()->andReturn(googleAuthProfile());
    Socialite::shouldReceive('driver')->with('google')->twice()->andReturn($provider);
    googleAuthIdentity(UserFactory::new()->create());

    $this->get('/api/v1/auth/google/redirect?return='.urlencode($requested))->assertRedirect('https://accounts.google.com/o/oauth2/auth?state=s');
    $response = $this->get('/api/v1/auth/google/callback');
    $response->assertRedirect($expected.'?google=ok&action=login');
    expect($response->headers->get('Location'))->not->toContain('evil');
})->with([
    'flowt' => ['http://localhost:5173/', 'http://localhost:5173/'],
    'trimmed entry' => ['https://zenith.example.test/app', 'https://zenith.example.test/app'],
    'not allowed' => ['https://evil.example.test/', '/console'],
    'prefix of allowed' => ['http://localhost:5173/evil', '/console'],
]);

it('returns to the frontend of a catalog application without listing it in AETHER_GOOGLE_RETURN_URLS', function (string $frontendUrl, string $requested, ApplicationStatus $status, string $expected) {
    config(['platform.auth.google_return_urls' => ['http://localhost:5173/'], 'platform.auth.google_return_url' => '/console']);
    ApplicationFactory::new()->create(['key' => 'percha', 'frontend_url' => $frontendUrl, 'status' => $status]);
    $provider = Mockery::mock(GoogleProvider::class);
    $provider->shouldReceive('scopes')->once()->andReturnSelf();
    $provider->shouldReceive('redirect')->once()->andReturn(redirect()->away('https://accounts.google.com/o/oauth2/auth?state=s'));
    $provider->shouldReceive('user')->once()->andReturn(googleAuthProfile());
    Socialite::shouldReceive('driver')->with('google')->twice()->andReturn($provider);
    googleAuthIdentity(UserFactory::new()->create());

    $this->get('/api/v1/auth/google/redirect?return='.urlencode($requested))->assertRedirect('https://accounts.google.com/o/oauth2/auth?state=s');
    $this->get('/api/v1/auth/google/callback')->assertRedirect($expected.'?google=ok&action=login');
})->with([
    'same url' => ['https://percha.example.test', 'https://percha.example.test', ApplicationStatus::ACTIVE, 'https://percha.example.test'],
    'trailing slash in request' => ['https://percha.example.test', 'https://percha.example.test/', ApplicationStatus::DEVELOPMENT, 'https://percha.example.test/'],
    'trailing slash in catalog' => ['https://percha.example.test/', 'https://percha.example.test', ApplicationStatus::ACTIVE, 'https://percha.example.test'],
    'in a folder' => ['https://apps.example.test/percha/', 'https://apps.example.test/percha', ApplicationStatus::ACTIVE, 'https://apps.example.test/percha'],
    'subpath is not allowed' => ['https://percha.example.test', 'https://percha.example.test/evil', ApplicationStatus::ACTIVE, '/console'],
    'other host is not allowed' => ['https://percha.example.test', 'https://percha.example.test.evil.test', ApplicationStatus::ACTIVE, '/console'],
    'disabled application' => ['https://percha.example.test', 'https://percha.example.test', ApplicationStatus::DISABLED, '/console'],
]);

it('accepts a configured return URL without its trailing slash', function () {
    config(['platform.auth.google_return_urls' => ['https://flowt.example.test/']]);

    expect(GoogleAuthController::isAllowedReturnUrl('https://flowt.example.test'))->toBeTrue()
        ->and(GoogleAuthController::isAllowedReturnUrl('https://flowt.example.test/x'))->toBeFalse();
});
