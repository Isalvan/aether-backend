<?php

use Database\Factories\UserFactory;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Identity\Actions\CreateInvitation;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:3000']);
    $this->get('/sanctum/csrf-cookie');
    $this->withHeader('X-XSRF-TOKEN', csrf_token());
    $this->withoutMiddleware(ValidateCsrfToken::class);
});

it('registers an invited user and completes login, identity, and logout', function () {
    $invitation = app(CreateInvitation::class)->execute('new.user@aether.local');

    $registration = $this->postJson('/api/v1/auth/register', [
        'name' => 'New User',
        'email' => 'NEW.USER@AETHER.LOCAL',
        'password' => 'a-very-secure-password',
        'invitation_token' => $invitation['token'],
    ]);

    $registration->assertCreated()
        ->assertJsonPath('user.email', 'new.user@aether.local')
        ->assertJsonPath('user.status', 'active');

    $this->assertAuthenticated('web');
    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.name', 'New User');
    $this->postJson('/api/v1/auth/logout')->assertNoContent();
    $this->assertGuest('web');

    $this->postJson('/api/v1/auth/login', [
        'email' => 'new.user@aether.local',
        'password' => 'a-very-secure-password',
    ])->assertOk()->assertJsonPath('user.email', 'new.user@aether.local');
});

it('rejects registration without a valid invitation and does not enumerate users', function () {
    $response = $this->postJson('/api/v1/auth/register', [
        'name' => 'No Invite',
        'email' => 'no.invite@aether.local',
        'password' => 'a-very-secure-password',
        'invitation_token' => str_repeat('x', 32),
    ]);

    $response->assertUnprocessable()->assertJsonValidationErrors('invitation_token');
    expect($response->json('message'))->toBe('Los datos de invitación no son válidos.');
});

it('rejects invalid credentials and disabled accounts', function () {
    $user = UserFactory::new()->create([
        'email' => 'login@aether.local',
        'password' => 'a-very-secure-password',
    ]);

    $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'wrong-password',
    ])->assertUnprocessable()->assertJsonValidationErrors('email');

    $user->delete();

    $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'a-very-secure-password',
    ])->assertUnprocessable()->assertJsonValidationErrors('email');
});

it('rejects anonymous identity and ignores client role input', function () {
    $this->getJson('/api/v1/auth/me')->assertUnauthorized();

    $invitation = app(CreateInvitation::class)->execute('role.input@aether.local');
    $this->postJson('/api/v1/auth/register', [
        'name' => 'Role Input',
        'email' => 'role.input@aether.local',
        'password' => 'a-very-secure-password',
        'invitation_token' => $invitation['token'],
        'role' => 'admin',
    ])->assertCreated()->assertJsonPath('user.role', 'user');
});
