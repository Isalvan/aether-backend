<?php

use Database\Factories\UserFactory;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Identity\Actions\CreateInvitation;
use Platform\Identity\Actions\CreateInvitedUser;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:3000']);
    $this->get('/sanctum/csrf-cookie');
    $this->withHeader('X-XSRF-TOKEN', csrf_token());
});

it('registers an invited user and completes login, identity, and logout', function () {
    $invitation = app(CreateInvitation::class)->execute('new.user@aether.local');
    $previousUser = UserFactory::new()->create();

    $registration = $this->actingAs($previousUser, 'web')->withSession([
        'auth.google_reauthenticated_at' => ['user_id' => $previousUser->id, 'at' => now()->getTimestamp()],
    ])->postJson('/api/v1/auth/register', [
        'name' => 'New User',
        'email' => 'NEW.USER@AETHER.LOCAL',
        'password' => 'a-very-secure-password',
        'invitation_token' => $invitation['token'],
    ]);

    $registration->assertCreated()
        ->assertJsonPath('user.email', 'new.user@aether.local')
        ->assertJsonPath('user.status', 'active');

    $this->assertAuthenticated('web');
    $registration->assertSessionHas('session_version', 0)->assertSessionMissing('auth.google_reauthenticated_at');
    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.name', 'New User');
    $this->postJson('/api/v1/auth/logout')->assertNoContent();
    $this->assertGuest('web');

    $this->postJson('/api/v1/auth/login', [
        'email' => 'new.user@aether.local',
        'password' => 'a-very-secure-password',
    ])->assertOk()->assertJsonPath('user.email', 'new.user@aether.local');
});

it('clears Google reauthentication on password login as another user', function () {
    $previousUser = UserFactory::new()->create();
    $user = UserFactory::new()->create(['password' => 'a-very-secure-password']);

    $this->actingAs($previousUser, 'web')->withSession([
        'auth.google_reauthenticated_at' => ['user_id' => $previousUser->id, 'at' => now()->getTimestamp()],
    ])->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'a-very-secure-password',
    ])->assertOk()->assertJsonPath('user.id', $user->id)->assertSessionMissing('auth.google_reauthenticated_at');
});

it('returns the same generic credentials error for disabled accounts and wrong passwords', function () {
    $user = UserFactory::new()->disabled()->create([
        'email' => 'disabled.login@aether.local',
        'password' => 'a-very-secure-password',
    ]);

    $disabled = $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'a-very-secure-password',
    ])->assertUnprocessable()->assertJsonValidationErrors('email');

    $active = UserFactory::new()->create(['password' => 'a-very-secure-password']);
    $incorrect = $this->postJson('/api/v1/auth/login', [
        'email' => $active->email,
        'password' => 'wrong-password',
    ])->assertUnprocessable()->assertJsonValidationErrors('email');

    expect($disabled->json())->toBe($incorrect->json())
        ->and($disabled->json('message'))->toBe('Las credenciales no son válidas.');
    $this->assertGuest('web');
});

it('rejects anonymous logout with the generic unauthenticated response', function () {
    $this->postJson('/api/v1/auth/logout')->assertUnauthorized()
        ->assertExactJson(['message' => 'Unauthenticated.']);
});

it('validates registration input before consuming an invitation', function (string $field, ?string $value) {
    $invitation = app(CreateInvitation::class)->execute('validation@aether.local');
    $data = [
        'name' => 'Validation User',
        'email' => 'validation@aether.local',
        'password' => 'a-very-secure-password',
        'invitation_token' => $invitation['token'],
    ];

    if ($value === null) {
        unset($data[$field]);
    } else {
        $data[$field] = $value;
    }

    $this->postJson('/api/v1/auth/register', $data)
        ->assertUnprocessable()->assertJsonValidationErrors($field);

    expect($invitation['invitation']->fresh()->isPending())->toBeTrue();
    $this->assertGuest('web');
})->with([
    'short password' => ['password', 'short-pass'],
    'invalid email' => ['email', 'invalid-email'],
    'missing invitation token' => ['invitation_token', null],
]);

it('rejects a null byte in a registration password before consuming the invitation', function () {
    $invitation = app(CreateInvitation::class)->execute('null.byte@aether.local');

    $this->postJson('/api/v1/auth/register', [
        'name' => 'Validation User',
        'email' => 'null.byte@aether.local',
        'password' => "a-very-secure\0-password",
        'invitation_token' => $invitation['token'],
    ])->assertUnprocessable()->assertJsonValidationErrors('password')
        ->assertJsonPath('errors.password.0', 'La contraseña no puede contener bytes nulos.');

    expect($invitation['invitation']->fresh()->isPending())->toBeTrue();
    $this->assertDatabaseMissing('users', ['email' => 'null.byte@aether.local']);
    $this->assertGuest('web');
});

it('limits login requests to ten per minute per ip', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.42']);

    for ($attempt = 0; $attempt < 10; $attempt++) {
        $this->postJson('/api/v1/auth/login', [
            'email' => "rate.limit.{$attempt}@aether.local",
            'password' => 'wrong-password',
        ])->assertUnprocessable();
    }

    $this->postJson('/api/v1/auth/login', [
        'email' => 'rate.limit@aether.local',
        'password' => 'wrong-password',
    ])->assertStatus(429)->assertHeader('Retry-After');
});

it('limits failed logins per account even when they come from many ips', function () {
    UserFactory::new()->create(['email' => 'spread.attack@aether.local', 'password' => 'a-very-secure-password']);

    for ($attempt = 0; $attempt < 10; $attempt++) {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.($attempt + 1)])
            ->postJson('/api/v1/auth/login', ['email' => 'Spread.Attack@aether.local', 'password' => 'wrong-password'])
            ->assertUnprocessable();
    }

    // Ni siquiera la contraseña correcta entra mientras dura el bloqueo de la cuenta, y otra cuenta no se ve afectada.
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.50'])
        ->postJson('/api/v1/auth/login', ['email' => 'spread.attack@aether.local', 'password' => 'a-very-secure-password'])
        ->assertStatus(429)->assertHeader('Retry-After');
    $this->assertGuest('web');
    UserFactory::new()->create(['email' => 'other.account@aether.local', 'password' => 'a-very-secure-password']);
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.51'])
        ->postJson('/api/v1/auth/login', ['email' => 'other.account@aether.local', 'password' => 'a-very-secure-password'])
        ->assertOk();

    $this->travel(16)->minutes();
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.52'])
        ->postJson('/api/v1/auth/login', ['email' => 'spread.attack@aether.local', 'password' => 'a-very-secure-password'])
        ->assertOk();
});

it('resets the failed login count after a successful login', function () {
    UserFactory::new()->create(['email' => 'forgetful@aether.local', 'password' => 'a-very-secure-password']);
    $login = fn (string $password, int $ip) => $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.$ip])
        ->postJson('/api/v1/auth/login', ['email' => 'forgetful@aether.local', 'password' => $password]);

    for ($attempt = 0; $attempt < 9; $attempt++) {
        $login('wrong-password', $attempt + 1)->assertUnprocessable();
    }
    $login('a-very-secure-password', 20)->assertOk();
    $this->postJson('/api/v1/auth/logout')->assertNoContent();
    for ($attempt = 0; $attempt < 9; $attempt++) {
        $login('wrong-password', $attempt + 30)->assertUnprocessable();
    }
    $login('a-very-secure-password', 40)->assertOk();
});

it('returns the generic invitation error when the invited email already exists', function () {
    $email = 'taken@aether.local';
    $invitation = app(CreateInvitation::class)->execute($email);
    UserFactory::new()->create(['email' => $email]);

    $this->postJson('/api/v1/auth/register', [
        'name' => 'Invited User',
        'email' => $email,
        'password' => 'a-very-secure-password',
        'invitation_token' => $invitation['token'],
    ])->assertUnprocessable()
        ->assertJsonPath('errors.invitation_token.0', 'Los datos de invitación no son válidos.');

    expect($invitation['invitation']->fresh()->isPending())->toBeTrue();
    $this->assertGuest('web');
});

it('returns the generic invitation error when registration hits a unique constraint', function () {
    $email = 'concurrent@aether.local';
    $invitation = app(CreateInvitation::class)->execute($email);
    $password = 'a-very-secure-password';
    $this->mock(CreateInvitedUser::class)->shouldReceive('execute')
        ->with('Invited User', $email, $password, $invitation['token'])->once()
        ->andThrow(new UniqueConstraintViolationException('pgsql', 'insert into users ...', [], new PDOException('Conflicto de unicidad simulado')));

    $this->postJson('/api/v1/auth/register', [
        'name' => 'Invited User',
        'email' => $email,
        'password' => $password,
        'invitation_token' => $invitation['token'],
    ])->assertUnprocessable()
        ->assertJsonPath('errors.invitation_token.0', 'Los datos de invitación no son válidos.');

    $this->assertGuest('web');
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

it('answers in json to anonymous api requests that do not ask for json', function (string $method, string $uri) {
    $this->call($method, $uri, server: ['HTTP_ACCEPT' => '*/*'])
        ->assertUnauthorized()
        ->assertExactJson(['message' => 'Unauthenticated.']);
})->with([
    'identity' => ['GET', '/api/v1/auth/me'],
    'logout' => ['POST', '/api/v1/auth/logout'],
]);

it('answers in json to invalid api input that does not ask for json', function () {
    $this->call('POST', '/api/v1/auth/login', server: ['HTTP_ACCEPT' => '*/*'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email', 'password']);
});

it('does not spend the login rate limit on identity requests', function () {
    $user = UserFactory::new()->create(['password' => 'a-very-secure-password']);

    $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'a-very-secure-password',
    ])->assertOk();

    for ($request = 0; $request < 15; $request++) {
        $this->getJson('/api/v1/auth/me')->assertOk();
    }
});
