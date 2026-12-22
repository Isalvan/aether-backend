<?php

use Database\Factories\ApplicationFactory;
use Database\Factories\InvitationFactory;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as GoogleUser;
use Platform\Applications\ApplicationAccess;
use Platform\Applications\Enums\ApplicationStatus;
use Platform\Applications\Models\Application;
use Platform\Audit\Models\AuditEntry;
use Platform\Identity\Models\Invitation;
use Platform\Identity\Models\User;

uses(RefreshDatabase::class);

// El administrador pone un correo (invitación) o crea la cuenta, y esa persona entra directamente
// con Google o con su contraseña, con las aplicaciones elegidas ya concedidas y activadas.

beforeEach(function () {
    config([
        'services.google.client_id' => 'testing-client',
        'platform.auth.google_return_url' => '/console',
    ]);
    $this->admin = UserFactory::new()->admin()->create();
    $this->flowt = ApplicationFactory::new()->create(['key' => 'flowt', 'status' => ApplicationStatus::ACTIVE]);
    $this->zenith = ApplicationFactory::new()->create(['key' => 'zenith', 'status' => ApplicationStatus::ACTIVE]);
});

function directAccessGoogle(string $email = 'hermano@example.test'): void
{
    $profile = new GoogleUser;
    $profile->id = 'google-subject-hermano';
    $profile->email = $email;
    $profile->name = 'Hermano';
    $profile->user = ['sub' => 'google-subject-hermano', 'email' => $email, 'email_verified' => true];

    $provider = Mockery::mock(GoogleProvider::class);
    $provider->shouldReceive('user')->once()->andReturn($profile);
    Socialite::shouldReceive('driver')->with('google')->once()->andReturn($provider);
}

function directAccessAsAdmin($test): void
{
    $test->actingAs($test->admin, 'web')->withSession(['session_version' => $test->admin->session_version]);
}

it('lets an invited email sign in with Google without a token and grants the chosen applications', function () {
    directAccessAsAdmin($this);
    $this->postJson('/api/v1/admin/invitations', ['email' => 'Hermano@Example.test', 'applications' => ['flowt', 'zenith']])
        ->assertCreated()->assertJsonPath('invitation.applications', ['flowt', 'zenith']);
    $this->getJson('/api/v1/admin/invitations')->assertOk()->assertJsonPath('data.0.applications', ['flowt', 'zenith']);
    Auth::guard('web')->logout();
    Auth::forgetGuards();
    $this->flushSession();

    directAccessGoogle('HERMANO@example.test');
    $this->withSession(['google' => ['intent' => 'login']])->get('/api/v1/auth/google/callback')
        ->assertRedirect('/console?google=ok&action=registered');

    $user = User::where('email', 'hermano@example.test')->firstOrFail();
    $this->assertAuthenticatedAs($user, 'web');
    $access = app(ApplicationAccess::class);
    expect($access->hasAccess($user, $this->flowt))->toBeTrue()
        ->and($access->hasAccess($user, $this->zenith))->toBeTrue()
        ->and($user->password)->toBeNull()
        ->and($user->identities()->sole()->provider_subject)->toBe('google-subject-hermano')
        ->and(Invitation::sole()->accepted_by_user_id)->toBe($user->id);
    // La concesión queda a nombre del administrador que invitó.
    expect(AuditEntry::where('action', 'applications.access.granted')->pluck('actor_user_id')->unique()->all())->toBe([$this->admin->id]);
});

it('keeps Google sign-in closed without a pending invitation for that email', function (string $kind) {
    $invitation = InvitationFactory::new()->create(['email' => $kind === 'other-email' ? 'otro@example.test' : 'hermano@example.test']);
    match ($kind) {
        'expired' => $invitation->forceFill(['expires_at' => now()->subMinute()])->save(),
        'revoked' => $invitation->forceFill(['revoked_at' => now()])->save(),
        default => null,
    };

    directAccessGoogle();
    $this->withSession(['google' => ['intent' => 'login']])->get('/api/v1/auth/google/callback')
        ->assertRedirect('/console?google=error&code=not_allowed');

    $this->assertGuest('web');
    expect(User::where('email', 'hermano@example.test')->exists())->toBeFalse();
})->with(['other-email', 'expired', 'revoked']);

it('grants nothing extra for an invitation without applications', function () {
    InvitationFactory::new()->create(['email' => 'hermano@example.test']);

    directAccessGoogle();
    $this->withSession(['google' => ['intent' => 'login']])->get('/api/v1/auth/google/callback')
        ->assertRedirect('/console?google=ok&action=registered');

    $user = User::where('email', 'hermano@example.test')->firstOrFail();
    expect(app(ApplicationAccess::class)->hasAccess($user, $this->flowt))->toBeFalse();
});

it('rejects unknown applications when inviting', function () {
    directAccessAsAdmin($this);
    $this->postJson('/api/v1/admin/invitations', ['email' => 'hermano@example.test', 'applications' => ['nope']])
        ->assertUnprocessable()->assertJsonValidationErrors('applications.0');
    expect(Invitation::count())->toBe(0);
});

it('lets an admin create an account with a password that can sign in straight away', function () {
    InvitationFactory::new()->create(['email' => 'hermano@example.test']);
    directAccessAsAdmin($this);

    $this->postJson('/api/v1/admin/users', [
        'name' => 'Hermano',
        'email' => 'Hermano@example.test',
        'password' => 'una-clave-larga-segura',
        'applications' => ['flowt'],
    ])->assertCreated()->assertJsonPath('user.email', 'hermano@example.test')->assertJsonPath('user.status', 'active')
        ->assertJsonPath('user.role', 'user');

    $user = User::where('email', 'hermano@example.test')->firstOrFail();
    $access = app(ApplicationAccess::class);
    expect($access->hasAccess($user, $this->flowt))->toBeTrue()
        ->and($access->hasAccess($user, $this->zenith))->toBeFalse()
        ->and(Invitation::sole()->revoked_at)->not->toBeNull()
        ->and(AuditEntry::where('action', 'identity.user.created_by_admin')->sole()->actor_user_id)->toBe($this->admin->id);

    Auth::guard('web')->logout();
    Auth::forgetGuards();
    $this->flushSession();
    $this->postJson('/api/v1/auth/login', ['email' => 'hermano@example.test', 'password' => 'una-clave-larga-segura'])
        ->assertOk()->assertJsonPath('user.email', 'hermano@example.test');
});

it('refuses to create an account for an email already in use or with bad data', function () {
    UserFactory::new()->create(['email' => 'hermano@example.test']);
    directAccessAsAdmin($this);

    $this->postJson('/api/v1/admin/users', ['name' => 'H', 'email' => 'HERMANO@example.test', 'password' => 'una-clave-larga-segura'])
        ->assertConflict();
    $this->postJson('/api/v1/admin/users', ['name' => 'H', 'email' => 'otro@example.test', 'password' => 'corta'])
        ->assertUnprocessable()->assertJsonValidationErrors('password');
    $this->postJson('/api/v1/admin/users', ['name' => 'H', 'email' => 'otro@example.test', 'password' => 'una-clave-larga-segura', 'applications' => ['nope']])
        ->assertUnprocessable()->assertJsonValidationErrors('applications.0');
    expect(User::where('email', 'otro@example.test')->exists())->toBeFalse();
});

it('only lets admins create accounts', function () {
    $user = UserFactory::new()->create();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);

    $this->postJson('/api/v1/admin/users', ['name' => 'H', 'email' => 'hermano@example.test', 'password' => 'una-clave-larga-segura'])
        ->assertForbidden();
});

it('accepts applications on the invite command', function () {
    expect(Artisan::call('aether:invite', ['email' => 'hermano@example.test', '--app' => ['zenith']]))->toBe(0);
    expect(Invitation::sole()->application_ids)->toBe([$this->zenith->id]);

    expect(Artisan::call('aether:invite', ['email' => 'otro@example.test', '--app' => ['nope']]))->toBe(1);
    expect(Invitation::count())->toBe(1);
    expect(Application::count())->toBe(2);
});
