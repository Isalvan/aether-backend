<?php

use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Audit\Models\AuditEntry;
use Platform\Identity\Actions\ChangePassword;
use Platform\Identity\Actions\RevokeOtherSessions;
use Platform\Identity\Http\Middleware\EnsureAccountSessionIsValid;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withCredentials()->withHeader('Origin', 'http://localhost:3000');
    $this->user = UserFactory::new()->create(['password' => 'old-secure-password']);
});

dataset('account password operations', [
    'cambiar contraseña' => ['PUT', '/password', [
        'current_password' => 'old-secure-password',
        'password' => 'new-secure-password',
        'password_confirmation' => 'new-secure-password',
    ], 'identity.user.password_changed'],
    'cerrar sesiones' => ['POST', '/sessions/revoke-others', [], 'identity.user.sessions_revoked'],
]);

it('requires authentication for account password operations', function (string $method, string $path, array $data, string $action) {
    $this->json($method, '/api/v1/account'.$path, $data)->assertUnauthorized();
    expect(AuditEntry::count())->toBe(0);
})->with('account password operations');

it('rejects a session revoked between its creation and the request', function (string $method, string $path, array $data, string $action) {
    Auth::forgetGuards();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => $this->user->session_version]);
    $oldHash = $this->user->getAuthPassword();
    DB::table('users')->where('id', $this->user->id)->increment('session_version');

    $this->json($method, '/api/v1/account'.$path, $data)->assertUnauthorized()
        ->assertExactJson(['message' => 'Unauthenticated.'])
        ->assertSessionMissing('session_version');
    $this->assertGuest('web');
    expect($this->user->fresh()->session_version)->toBe(1)
        ->and($this->user->fresh()->getAuthPassword())->toBe($oldHash)
        ->and(AuditEntry::count())->toBe(0);
})->with('account password operations');

it('invalidates the requesting session when revocation occurs after the middleware check', function (string $method, string $path, array $data, string $action) {
    Auth::forgetGuards();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => $this->user->session_version]);
    $oldHash = $this->user->getAuthPassword();
    $oldSessionId = session()->getId();
    $actionClass = $method === 'PUT' ? ChangePassword::class : RevokeOtherSessions::class;
    $resolved = false;

    // Laravel resuelve la acción al invocar el controlador, después de los middleware.
    // Adelantar la versión aquí reproduce la revocación antes de tomar el bloqueo de fila.
    $this->app->bind($actionClass, function ($app) use ($actionClass, &$resolved) {
        $resolved = true;
        DB::table('users')->where('id', $this->user->id)->increment('session_version');

        return new $actionClass($app->make(RecordAuditEntry::class));
    });

    $this->json($method, '/api/v1/account'.$path, $data)->assertUnauthorized()
        ->assertExactJson(['message' => 'Unauthenticated.'])
        ->assertSessionMissing('session_version');
    $this->assertGuest('web');
    expect($resolved)->toBeTrue()
        ->and(session()->getId())->not->toBe($oldSessionId)
        ->and($this->user->fresh()->session_version)->toBe(1)
        ->and($this->user->fresh()->getAuthPassword())->toBe($oldHash)
        ->and(AuditEntry::count())->toBe(0);
})->with('account password operations');

it('rejects a missing or non-integer session version in the controller', function (string $method, string $path, array $data, string $action, mixed $version) {
    $this->withoutMiddleware(EnsureAccountSessionIsValid::class);
    Auth::forgetGuards();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => $version]);
    $oldHash = $this->user->getAuthPassword();

    $this->json($method, '/api/v1/account'.$path, $data)->assertUnauthorized()
        ->assertExactJson(['message' => 'Unauthenticated.'])
        ->assertSessionMissing('session_version');
    $this->assertGuest('web');
    expect($this->user->fresh()->session_version)->toBe(0)
        ->and($this->user->fresh()->getAuthPassword())->toBe($oldHash)
        ->and(AuditEntry::count())->toBe(0);
})->with('account password operations')->with([
    'ausente' => [null],
    'cadena numérica' => ['0'],
    'decimal' => [0.0],
    'booleano' => [false],
    'array' => [[]],
]);

it('keeps the current real session and rejects another session opened before the operation', function (string $method, string $path, array $data, string $action) {
    // Dos inicios de sesión independientes, persistidos por el driver array de las pruebas.
    $login = function (): string {
        session()->flush();
        session()->setId(Str::random(40));
        $this->withCookie(config('session.cookie'), session()->getId());
        Auth::forgetGuards();
        $this->postJson('/api/v1/auth/login', [
            'email' => $this->user->email,
            'password' => 'old-secure-password',
        ])->assertOk()->assertSessionHas('session_version', 0);

        return session()->getId();
    };
    $otherSession = $login();
    $currentSession = $login();
    $oldHash = $this->user->getAuthPassword();
    $this->withCookie(config('session.cookie'), $currentSession);
    Auth::forgetGuards();

    $this->json($method, '/api/v1/account'.$path, $data)
        ->assertNoContent()->assertSessionHas('session_version', 1);
    $rotatedSession = session()->getId();
    expect($rotatedSession)->not->toBe($currentSession);

    $this->withCookie(config('session.cookie'), $rotatedSession);
    Auth::forgetGuards();
    $this->getJson('/api/v1/auth/me')->assertOk();

    // Cargar de nuevo la otra sesión desde su almacenamiento, sin sustituir su versión.
    session()->flush();
    session()->setId($otherSession);
    session()->start();
    $this->withCookie(config('session.cookie'), $otherSession);
    Auth::forgetGuards();
    $this->getJson('/api/v1/auth/me')->assertUnauthorized();

    $account = $this->user->fresh();
    expect($account->session_version)->toBe(1);
    if ($method === 'PUT') {
        expect(Hash::check('old-secure-password', $account->getAuthPassword()))->toBeFalse()
            ->and(Hash::check('new-secure-password', $account->getAuthPassword()))->toBeTrue();
    } else {
        expect($account->getAuthPassword())->toBe($oldHash);
    }

    $entry = AuditEntry::where('action', $action)->sole();
    expect($entry->actor_user_id)->toBe($account->id)
        ->and($entry->actor_type)->toBe('user')
        ->and($entry->target_id)->toBe($account->id)
        ->and($entry->target_type)->toBe($account->getMorphClass())
        ->and($entry->metadata)->toBe([])
        ->and($entry->result)->toBe('success');

    $this->withCookie(config('session.cookie'), session()->getId());
    Auth::forgetGuards();
    $this->postJson('/api/v1/auth/login', [
        'email' => $account->email,
        'password' => $method === 'PUT' ? 'old-secure-password' : 'wrong-secure-password',
    ])->assertUnprocessable();
    Auth::forgetGuards();
    $this->postJson('/api/v1/auth/login', [
        'email' => $account->email,
        'password' => $method === 'PUT' ? 'new-secure-password' : 'old-secure-password',
    ])->assertOk();
})->with('account password operations');

dataset('invalid account passwords', [
    'actual ausente' => [null, 'new-secure-password', 'new-secure-password', 'current_password'],
    'actual incorrecta' => ['wrong-password', 'new-secure-password', 'new-secure-password', 'current_password'],
    'confirmación ausente' => ['old-secure-password', 'new-secure-password', null, 'password'],
    'confirmación distinta' => ['old-secure-password', 'new-secure-password', 'another-password', 'password'],
    'corta' => ['old-secure-password', 'short', 'short', 'password'],
    'larga' => ['old-secure-password', str_repeat('x', 256), str_repeat('x', 256), 'password'],
    'igual a la actual' => ['old-secure-password', 'old-secure-password', 'old-secure-password', 'password'],
]);

it('rejects invalid password changes without mutation or audit', function (?string $current, string $password, ?string $confirmation, string $field) {
    Auth::forgetGuards();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => $this->user->session_version]);
    $oldHash = $this->user->getAuthPassword();
    $data = ['password' => $password];
    if ($current !== null) {
        $data['current_password'] = $current;
    }
    if ($confirmation !== null) {
        $data['password_confirmation'] = $confirmation;
    }

    $this->putJson('/api/v1/account/password', $data)->assertUnprocessable()->assertJsonValidationErrors($field);
    expect($this->user->fresh()->getAuthPassword())->toBe($oldHash)
        ->and($this->user->fresh()->session_version)->toBe(0)
        ->and(AuditEntry::count())->toBe(0);
})->with('invalid account passwords');

it('rejects a null byte in a new account password before hashing', function () {
    Auth::forgetGuards();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => $this->user->session_version]);
    $oldHash = $this->user->getAuthPassword();
    $password = "new-secure\0-password";

    $this->putJson('/api/v1/account/password', [
        'current_password' => 'old-secure-password',
        'password' => $password,
        'password_confirmation' => $password,
    ])->assertUnprocessable()->assertJsonValidationErrors('password')
        ->assertJsonPath('errors.password.0', 'La contraseña no puede contener bytes nulos.');

    expect($this->user->fresh()->getAuthPassword())->toBe($oldHash)
        ->and($this->user->fresh()->session_version)->toBe(0)
        ->and(AuditEntry::count())->toBe(0);
});

it('sets a password without asking for the current one and only affects the authenticated owner', function () {
    $this->user->forceFill(['password' => null])->save();
    $other = UserFactory::new()->create();
    $otherHash = $other->getAuthPassword();
    Auth::forgetGuards();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => 0]);

    $this->putJson('/api/v1/account/password', [
        'password' => 'new-secure-password',
        'password_confirmation' => 'new-secure-password',
        'user_id' => $other->id,
    ])->assertNoContent()->assertSessionHas('session_version', 1);
    $this->getJson('/api/v1/auth/me')->assertOk();

    expect(Hash::check('new-secure-password', $this->user->fresh()->getAuthPassword()))->toBeTrue()
        ->and($other->fresh()->getAuthPassword())->toBe($otherHash)
        ->and($other->fresh()->session_version)->toBe(0);
    $entry = AuditEntry::sole();
    expect($entry->action)->toBe('identity.user.password_set')
        ->and($entry->actor_user_id)->toBe($this->user->id)
        ->and($entry->target_id)->toBe($this->user->id)
        ->and($entry->metadata)->toBe([]);
});

it('limits each sensitive endpoint to six requests per minute', function (string $method, string $path, array $data, string $action) {
    Auth::forgetGuards();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => 0]);
    // Cambios inválidos siguen contando; cerrar sesiones conserva la sesión actual.
    if ($method === 'PUT') {
        $data['current_password'] = 'wrong-password';
    }

    for ($attempt = 0; $attempt < 6; $attempt++) {
        $response = $this->json($method, '/api/v1/account'.$path, $data);
        $method === 'PUT' ? $response->assertUnprocessable() : $response->assertNoContent();
    }
    $this->json($method, '/api/v1/account'.$path, $data)->assertTooManyRequests();
})->with('account password operations');

it('shares the sensitive limit across the operations of one account', function () {
    Auth::forgetGuards();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => 0]);
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $this->putJson('/api/v1/account/password', [])->assertUnprocessable();
        $this->postJson('/api/v1/account/sessions/revoke-others')->assertNoContent();
    }
    $this->postJson('/api/v1/account/sessions/revoke-others')->assertTooManyRequests();

    expect($this->user->fresh()->session_version)->toBe(3);
});

it('acts only on the authenticated account even if another user id is sent', function () {
    $other = UserFactory::new()->create();
    Auth::forgetGuards();
    $this->actingAs($other, 'web')->withSession(['session_version' => $other->session_version]);

    $this->postJson('/api/v1/account/sessions/revoke-others', ['user_id' => $this->user->id])->assertNoContent();

    expect($this->user->fresh()->session_version)->toBe(0)
        ->and($other->fresh()->session_version)->toBe(1);
});
