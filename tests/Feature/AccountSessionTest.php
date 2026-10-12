<?php

use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Platform\Identity\Actions\DisableUser;
use Platform\Identity\Actions\EnableUser;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withCredentials();
    $this->withHeader('Origin', 'http://localhost:3000');
    $this->user = UserFactory::new()->create([
        'email' => 'session@aether.local',
        'password' => 'a-very-secure-password',
    ]);

    $this->postJson('/api/v1/auth/login', [
        'email' => $this->user->email,
        'password' => 'a-very-secure-password',
    ])->assertOk()->assertSessionHas('session_version', 0);

    $this->sessionId = session()->getId();
    $this->csrfToken = session()->token();
    $this->withCookie(config('session.cookie'), $this->sessionId);
    Auth::forgetGuards();
});

it('keeps a current active account session valid across requests', function () {
    $this->getJson('/api/v1/auth/me')->assertOk()
        ->assertJsonPath('user.email', $this->user->email)
        ->assertSessionHas('session_version', 0);
    $this->assertAuthenticated('web');
});

it('invalidates an open session after disabling the account', function () {
    app(DisableUser::class)->execute($this->user);

    $this->getJson('/api/v1/auth/me')
        ->assertUnauthorized()
        ->assertExactJson(['message' => 'Unauthenticated.'])
        ->assertSessionMissing('session_version');

    $this->assertGuest('web');
    expect(session()->getId())->not->toBe($this->sessionId)
        ->and(session()->token())->not->toBe($this->csrfToken);
});

it('invalidates an open session after soft deleting the account', function () {
    $this->user->delete();

    $this->getJson('/api/v1/auth/me')
        ->assertUnauthorized()
        ->assertExactJson(['message' => 'Unauthenticated.'])
        ->assertSessionMissing('session_version');

    $this->assertGuest('web');
    expect(session()->getId())->not->toBe($this->sessionId)
        ->and(session()->token())->not->toBe($this->csrfToken);
});

it('does not revive a session after disabling and enabling but allows a new login', function () {
    app(DisableUser::class)->execute($this->user);
    app(EnableUser::class)->execute($this->user);

    $this->getJson('/api/v1/auth/me')->assertUnauthorized()
        ->assertExactJson(['message' => 'Unauthenticated.']);
    $this->assertGuest('web');

    $this->withCookie(config('session.cookie'), session()->getId());
    Auth::forgetGuards();
    $this->postJson('/api/v1/auth/login', [
        'email' => $this->user->email,
        'password' => 'a-very-secure-password',
    ])->assertOk()->assertSessionHas('session_version', 2);

    $this->withCookie(config('session.cookie'), session()->getId());
    Auth::forgetGuards();
    $this->getJson('/api/v1/auth/me')->assertOk();
    $this->assertAuthenticated('web');
});

it('does not revive a session after deleting and restoring the account', function () {
    $this->user->delete();
    $this->user->restore();

    expect($this->user->fresh()->session_version)->toBe(2);
    $this->getJson('/api/v1/auth/me')->assertUnauthorized()
        ->assertExactJson(['message' => 'Unauthenticated.']);
    $this->assertGuest('web');
});

it('rejects a session without a recorded version even for an active account', function () {
    session()->forget('session_version');
    session()->save();

    $this->getJson('/api/v1/auth/me')->assertUnauthorized()
        ->assertExactJson(['message' => 'Unauthenticated.']);
    $this->assertGuest('web');
});

it('rejects logout from an invalidated account session', function () {
    app(DisableUser::class)->execute($this->user);

    $this->postJson('/api/v1/auth/logout')->assertUnauthorized()
        ->assertExactJson(['message' => 'Unauthenticated.']);
    $this->assertGuest('web');
});
