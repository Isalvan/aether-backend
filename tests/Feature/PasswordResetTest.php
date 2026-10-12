<?php

use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Hashing\HashManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Platform\Audit\Models\AuditEntry;
use Platform\Identity\Actions\IssuePasswordReset;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withCredentials()->withHeader('Origin', 'http://localhost:3000');
    $this->user = UserFactory::new()->create(['password' => 'old-secure-password']);
    $this->admin = UserFactory::new()->admin()->create();
    $this->issued = app(IssuePasswordReset::class)->execute($this->user, $this->admin);
    $this->payload = [
        'email' => $this->user->email,
        'token' => $this->issued['token'],
        'password' => 'reset-secure-password',
        'password_confirmation' => 'reset-secure-password',
    ];
});

it('rejects a pending reset token after the owner changes the password', function () {
    $invalid = $this->payload;
    $invalid['token'] = 'invalid-reset-token';
    $generic = $this->postJson('/api/v1/auth/password/reset', $invalid)->assertUnprocessable()->json();
    Auth::forgetGuards();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => $this->user->session_version]);

    $this->putJson('/api/v1/account/password', [
        'current_password' => 'old-secure-password',
        'password' => 'new-secure-password',
        'password_confirmation' => 'new-secure-password',
    ])->assertNoContent()->assertSessionHas('session_version', 1);
    $changedHash = $this->user->fresh()->getAuthPassword();
    $auditCount = AuditEntry::count();
    expect(DB::table('password_reset_tokens')->where('email', $this->user->email)->exists())->toBeFalse();

    $this->postJson('/api/v1/auth/password/reset', $this->payload)->assertUnprocessable()
        ->assertExactJson($generic)->assertJsonValidationErrors('token');

    expect($this->user->fresh()->getAuthPassword())->toBe($changedHash)
        ->and(Hash::check('new-secure-password', $changedHash))->toBeTrue()
        ->and(Hash::check('reset-secure-password', $changedHash))->toBeFalse()
        ->and($this->user->fresh()->session_version)->toBe(1)
        ->and(AuditEntry::count())->toBe($auditCount)
        ->and(AuditEntry::where('action', 'identity.user.password_reset_completed')->count())->toBe(0);
});

it('rejects a null byte in a reset password without consuming the token', function () {
    $oldHash = $this->user->getAuthPassword();
    $oldToken = DB::table('password_reset_tokens')->where('email', $this->user->email)->value('token');
    $auditCount = AuditEntry::count();
    $password = "reset-secure\0-password";
    $this->payload['password'] = $password;
    $this->payload['password_confirmation'] = $password;

    $this->postJson('/api/v1/auth/password/reset', $this->payload)->assertUnprocessable()
        ->assertJsonValidationErrors('password')
        ->assertJsonPath('errors.password.0', 'La contraseña no puede contener bytes nulos.');

    expect($this->user->fresh()->getAuthPassword())->toBe($oldHash)
        ->and($this->user->fresh()->session_version)->toBe(0)
        ->and(DB::table('password_reset_tokens')->where('email', $this->user->email)->value('token'))->toBe($oldToken)
        ->and(AuditEntry::count())->toBe($auditCount);
});

it('resets a password without logging in and invalidates all previously opened real sessions', function () {
    $login = function (): string {
        session()->flush();
        session()->setId(Str::random(40));
        $this->withCookie(config('session.cookie'), session()->getId());
        Auth::forgetGuards();
        $this->postJson('/api/v1/auth/login', [
            'email' => $this->user->email,
            'password' => 'old-secure-password',
        ])->assertOk();

        return session()->getId();
    };
    $sessions = [$login(), $login()];
    session()->flush();
    session()->setId(Str::random(40));
    $this->withCookie(config('session.cookie'), session()->getId());
    Auth::forgetGuards();

    $this->postJson('/api/v1/auth/password/reset', $this->payload)->assertNoContent()
        ->assertSessionMissing('session_version');
    $this->assertGuest('web');
    $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    expect(Hash::check('reset-secure-password', $this->user->fresh()->getAuthPassword()))->toBeTrue()
        ->and(Hash::check('old-secure-password', $this->user->fresh()->getAuthPassword()))->toBeFalse()
        ->and($this->user->fresh()->session_version)->toBe(1)
        ->and(DB::table('password_reset_tokens')->count())->toBe(0);

    foreach ($sessions as $id) {
        session()->flush();
        session()->setId($id);
        session()->start();
        $this->withCookie(config('session.cookie'), $id);
        Auth::forgetGuards();
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    $entry = AuditEntry::where('action', 'identity.user.password_reset_completed')->sole();
    expect($entry->actor_type)->toBe('system')
        ->and($entry->actor_user_id)->toBeNull()
        ->and($entry->target_id)->toBe($this->user->id)
        ->and($entry->target_type)->toBe($this->user->getMorphClass())
        ->and($entry->metadata)->toBe([])
        ->and($entry->result)->toBe('success');
    foreach ([$this->issued['token'], 'reset-secure-password', $this->user->fresh()->getAuthPassword()] as $secret) {
        expect($entry->toJson())->not->toContain($secret);
    }

    $this->withCookie(config('session.cookie'), session()->getId());
    Auth::forgetGuards();
    $this->postJson('/api/v1/auth/login', [
        'email' => $this->user->email,
        'password' => 'old-secure-password',
    ])->assertUnprocessable();
    Auth::forgetGuards();
    $this->postJson('/api/v1/auth/login', [
        'email' => $this->user->email,
        'password' => 'reset-secure-password',
    ])->assertOk();
});

it('returns exactly the same json for every rejected reset', function (string $case) {
    $invalid = $this->payload;
    $invalid['token'] = 'invalid-reset-token';
    $generic = $this->postJson('/api/v1/auth/password/reset', $invalid)->assertUnprocessable()->json();
    $payload = $this->payload;

    switch ($case) {
        case 'reutilizado':
            $this->postJson('/api/v1/auth/password/reset', $payload)->assertNoContent();
            break;
        case 'caducado':
            $this->travel((int) config('platform.auth.password_reset_ttl_minutes'))->minutes();
            break;
        case 'otro usuario':
            $other = UserFactory::new()->create();
            app(IssuePasswordReset::class)->execute($other, $this->admin);
            $payload['email'] = $other->email;
            break;
        case 'correo inexistente':
            $payload['email'] = 'missing@aether.local';
            break;
        case 'deshabilitado':
            $this->user->forceFill(['status' => 'disabled'])->save();
            break;
        case 'eliminado':
            $this->user->delete();
            break;
        case 'token inválido':
            $payload['token'] = 'another-invalid-token';
            break;
    }
    $oldHash = $this->user->fresh()?->getAuthPassword();
    $version = $this->user->fresh()?->session_version;
    $auditCount = AuditEntry::count();
    $tokens = DB::table('password_reset_tokens')->get()->toArray();

    $this->postJson('/api/v1/auth/password/reset', $payload)->assertUnprocessable()->assertExactJson($generic)
        ->assertJsonValidationErrors('token');
    expect(AuditEntry::count())->toBe($auditCount)
        ->and(DB::table('password_reset_tokens')->get()->toArray())->toEqual($tokens);
    if ($case !== 'eliminado') {
        expect($this->user->fresh()->getAuthPassword())->toBe($oldHash)
            ->and($this->user->fresh()->session_version)->toBe($version);
    }
})->with(['reutilizado', 'caducado', 'otro usuario', 'correo inexistente', 'deshabilitado', 'eliminado', 'token inválido']);

it('checks a hash even when the email does not exist', function () {
    // Hasher real que cuenta las comprobaciones: un mock parcial de la fachada pierde la configuración.
    $hasher = new class(app()) extends HashManager
    {
        public int $checks = 0;

        public function check(#[SensitiveParameter] $value, $hashedValue, array $options = []): bool
        {
            $this->checks++;

            return parent::check($value, $hashedValue, $options);
        }
    };
    Hash::swap($hasher);
    $this->payload['email'] = 'missing@aether.local';
    $this->postJson('/api/v1/auth/password/reset', $this->payload)->assertUnprocessable()
        ->assertJsonValidationErrors('token');

    expect($hasher->checks)->toBe(1);
});

it('rejects a token belonging to a deleted account after its email is reused', function () {
    $invalid = $this->payload;
    $invalid['token'] = 'invalid-reset-token';
    $generic = $this->postJson('/api/v1/auth/password/reset', $invalid)->assertUnprocessable()->json();
    $this->user->delete();
    $replacement = UserFactory::new()->create(['email' => $this->user->email]);
    $oldHash = $replacement->getAuthPassword();

    $this->postJson('/api/v1/auth/password/reset', $this->payload)->assertUnprocessable()->assertExactJson($generic);
    expect($replacement->fresh()->getAuthPassword())->toBe($oldHash)
        ->and($replacement->fresh()->session_version)->toBe(0);

    $issued = app(IssuePasswordReset::class)->execute($replacement, $this->admin);
    $this->payload['token'] = $issued['token'];
    $this->postJson('/api/v1/auth/password/reset', $this->payload)->assertNoContent();
    expect(Hash::check('reset-secure-password', $replacement->fresh()->getAuthPassword()))->toBeTrue();
});

it('uses the platform ttl even when it is shorter or longer than a resolved broker ttl', function (int $ttl, int $elapsed, bool $valid) {
    Password::broker('users');
    config(['platform.auth.password_reset_ttl_minutes' => $ttl]);
    $this->travelTo(now()->startOfSecond());
    $issued = app(IssuePasswordReset::class)->execute($this->user, $this->admin);
    expect($issued['expires_at'])->toBe(now()->addMinutes($ttl)->toISOString());
    $this->payload['token'] = $issued['token'];
    $this->travel($elapsed)->minutes();

    $response = $this->postJson('/api/v1/auth/password/reset', $this->payload);
    if ($valid) {
        $response->assertNoContent();
    } else {
        $response->assertUnprocessable()->assertJsonValidationErrors('token');
    }
})->with([
    'antes de caducar con TTL corto' => [5, 4, true],
    'caducidad exacta con TTL corto' => [5, 5, false],
    'TTL largo supera los 60 minutos del broker' => [120, 61, true],
    'caducidad exacta con TTL largo' => [120, 120, false],
]);

it('normalizes email and allows a passwordless account to reset', function () {
    $this->user->forceFill(['password' => null])->save();
    $this->payload['email'] = strtoupper($this->user->email);
    $this->postJson('/api/v1/auth/password/reset', $this->payload)->assertNoContent();
    expect(Hash::check('reset-secure-password', $this->user->fresh()->getAuthPassword()))->toBeTrue();
    $this->assertGuest('web');
});

dataset('invalid reset password fields', [
    'corta' => ['password', 'short', 'password'],
    'larga' => ['password', str_repeat('x', 256), 'password'],
    'contraseña ausente' => ['password', null, 'password'],
    'confirmación ausente' => ['password_confirmation', null, 'password_confirmation'],
    'confirmación distinta' => ['password_confirmation', 'another-secure-password', 'password'],
    'correo incorrecto' => ['email', 'not-an-email', 'email'],
    'correo ausente' => ['email', null, 'email'],
    'token ausente' => ['token', null, 'token'],
]);

it('validates input without consuming the reset token', function (string $key, ?string $value, string $field) {
    if ($value === null) {
        unset($this->payload[$key]);
    } else {
        $this->payload[$key] = $value;
    }
    $oldHash = $this->user->getAuthPassword();
    $this->postJson('/api/v1/auth/password/reset', $this->payload)->assertUnprocessable()
        ->assertJsonValidationErrors($field);
    expect($this->user->fresh()->getAuthPassword())->toBe($oldHash)
        ->and($this->user->fresh()->session_version)->toBe(0)
        ->and(DB::table('password_reset_tokens')->count())->toBe(1)
        ->and(AuditEntry::where('action', 'identity.user.password_reset_completed')->count())->toBe(0);
})->with('invalid reset password fields');
