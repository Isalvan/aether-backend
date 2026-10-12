<?php

use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Platform\Audit\Models\AuditEntry;
use Platform\Identity\Enums\UserRole;
use Platform\Identity\Enums\UserStatus;
use Platform\Identity\Models\User;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withHeader('Origin', 'http://localhost:3000');
    $this->admin = UserFactory::new()->admin()->create();
});

dataset('admin user endpoints', [
    'listado' => ['GET', '/users', []],
    'consulta' => ['GET', '/users/{user}', []],
    'estado' => ['PATCH', '/users/{user}/status', ['status' => 'disabled']],
    'rol' => ['PATCH', '/users/{user}/role', ['role' => 'admin']],
    'borrado' => ['DELETE', '/users/{user}', []],
    'restauración' => ['POST', '/users/{user}/restore', []],
]);

it('requires authentication on every user endpoint and returns json without an accept header', function (string $method, string $path, array $data) {
    $target = UserFactory::new()->create();
    $uri = '/api/v1/admin'.str_replace('{user}', $target->id, $path);

    $this->call($method, $uri, $data, server: ['HTTP_ACCEPT' => '*/*'])
        ->assertUnauthorized()->assertHeader('Content-Type', 'application/json');

    expect(AuditEntry::count())->toBe(0)
        ->and($target->fresh()->session_version)->toBe(0);
})->with('admin user endpoints');

it('denies non administrators on every user endpoint', function (string $method, string $path, array $data) {
    $user = UserFactory::new()->create();
    $target = UserFactory::new()->create();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);

    $this->json($method, '/api/v1/admin'.str_replace('{user}', $target->id, $path), $data)
        ->assertForbidden()->assertHeader('Content-Type', 'application/json');

    expect(AuditEntry::count())->toBe(0)
        ->and($target->fresh()->session_version)->toBe(0);
})->with('admin user endpoints');

it('rejects disabled administrators on every user endpoint', function (string $method, string $path, array $data) {
    $admin = UserFactory::new()->admin()->disabled()->create();
    $target = UserFactory::new()->create();
    $this->actingAs($admin, 'web')->withSession(['session_version' => $admin->session_version]);

    $this->json($method, '/api/v1/admin'.str_replace('{user}', $target->id, $path), $data)->assertUnauthorized();
    expect(AuditEntry::count())->toBe(0);
})->with('admin user endpoints');

it('returns json 404 for nonexistent and malformed uuids on every target endpoint', function (string $method, string $path, array $data) {
    if (! str_contains($path, '{user}')) {
        $this->expectNotToPerformAssertions();

        return;
    }

    $this->actingAs($this->admin, 'web')->withSession(['session_version' => $this->admin->session_version]);

    foreach ([(string) Str::uuid7(), 'not-a-uuid'] as $id) {
        $this->json($method, '/api/v1/admin'.str_replace('{user}', $id, $path), $data)
            ->assertNotFound()->assertHeader('Content-Type', 'application/json');
    }
})->with('admin user endpoints');

it('lists only live accounts by default and paginates in descending creation order', function () {
    $this->admin->forceFill(['created_at' => now()->subDays(10)])->save();
    $old = UserFactory::new()->create(['created_at' => now()->subDays(3)]);
    $disabled = UserFactory::new()->disabled()->create(['created_at' => now()->subDays(2)]);
    $new = UserFactory::new()->create(['created_at' => now()->subDay()]);
    $deleted = UserFactory::new()->create();
    $deleted->delete();
    $this->actingAs($this->admin, 'web')->withSession(['session_version' => $this->admin->session_version]);

    $this->getJson('/api/v1/admin/users')->assertOk()->assertJsonCount(4, 'data')
        ->assertJsonPath('data.0.id', $new->id)
        ->assertJsonPath('data.1.id', $disabled->id)
        ->assertJsonPath('data.2.id', $old->id)
        ->assertJsonPath('meta', ['current_page' => 1, 'per_page' => 25, 'total' => 4, 'last_page' => 1]);

    $this->getJson('/api/v1/admin/users?per_page=2&page=2')->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $old->id)
        ->assertJsonPath('meta', ['current_page' => 2, 'per_page' => 2, 'total' => 4, 'last_page' => 2]);
});

it('filters status and role and searches name or email without case sensitivity', function () {
    $active = UserFactory::new()->create(['name' => 'Nombre Singular', 'email' => 'unique.active@aether.local']);
    $disabledAdmin = UserFactory::new()->admin()->disabled()->create(['name' => 'Otro nombre', 'email' => 'unique.disabled@aether.local']);
    $deleted = UserFactory::new()->create(['name' => 'Nombre Singular eliminado']);
    $deleted->delete();
    $this->actingAs($this->admin, 'web')->withSession(['session_version' => $this->admin->session_version]);

    $this->getJson('/api/v1/admin/users?status=active&role=user')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $active->id);
    $this->getJson('/api/v1/admin/users?status=disabled&role=admin')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $disabledAdmin->id);
    $this->getJson('/api/v1/admin/users?search=SiNgUlAr')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $active->id);
    $this->getJson('/api/v1/admin/users?search=UNIQUE.DISABLED')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $disabledAdmin->id);
    $this->getJson('/api/v1/admin/users?status=deleted&role=user&search=SINGULAR')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $deleted->id)
        ->assertJsonPath('data.0.status', 'deleted');
});

it('treats search wildcards as literal substrings', function () {
    $literal = UserFactory::new()->create(['name' => 'Nombre %_ especial']);
    UserFactory::new()->create(['name' => 'Nombre distinto']);
    $this->actingAs($this->admin, 'web')->withSession(['session_version' => $this->admin->session_version]);

    $this->getJson('/api/v1/admin/users?search='.urlencode('%_'))->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $literal->id);
});

it('validates list filters and pagination', function (string $query, string $field) {
    $this->actingAs($this->admin, 'web')->withSession(['session_version' => $this->admin->session_version]);

    $this->getJson('/api/v1/admin/users?'.$query)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    ['per_page=0', 'per_page'],
    ['per_page=101', 'per_page'],
    ['per_page=abc', 'per_page'],
    ['page=0', 'page'],
    ['page=1.5', 'page'],
    ['status=pending', 'status'],
    ['role=owner', 'role'],
    ['search[]=invalid', 'search'],
    ['search='.str_repeat('a', 256), 'search'],
]);

it('returns only administrative fields and iso dates for live and deleted accounts', function () {
    $target = UserFactory::new()->create(['last_login_at' => now()]);
    $this->actingAs($this->admin, 'web')->withSession(['session_version' => $this->admin->session_version]);

    foreach ([false, true] as $deleted) {
        if ($deleted) {
            $target->delete();
        }

        $response = $this->getJson('/api/v1/admin/users/'.$target->id)->assertOk();
        expect(array_keys($response->json('user')))->toBe([
            'id', 'name', 'email', 'status', 'role', 'last_login_at', 'created_at', 'deleted_at',
        ]);
        $response->assertJsonPath('user.last_login_at', $target->last_login_at->toISOString())
            ->assertJsonPath('user.created_at', $target->created_at->toISOString())
            ->assertJsonPath('user.deleted_at', $target->deleted_at?->toISOString());

        $list = $this->getJson('/api/v1/admin/users'.($deleted ? '?status=deleted' : ''))->assertOk();
        foreach ($list->json('data') as $payload) {
            expect(array_keys($payload))->toBe(array_keys($response->json('user')));
        }
    }
});

it('applies transitions idempotently with one version increment and one safe audit entry', function (
    string $method,
    string $suffix,
    array $data,
    string $initialStatus,
    string $initialRole,
    bool $deleted,
    string $status,
    string $role,
    string $action,
    string $from,
    string $to,
    int $code,
) {
    $target = UserFactory::new()->create(['status' => $initialStatus, 'role' => $initialRole]);
    if ($deleted) {
        $target->delete();
    }
    $version = $target->session_version;
    $this->actingAs($this->admin, 'web')->withSession(['session_version' => $this->admin->session_version]);
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.25']);
    $uri = '/api/v1/admin/users/'.$target->id.$suffix;

    for ($attempt = 0; $attempt < 2; $attempt++) {
        $response = $this->json($method, $uri, $data)->assertStatus($code);
        if ($code === 200) {
            $response->assertJsonPath('user.status', $status)->assertJsonPath('user.role', $role);
            expect(array_keys($response->json('user')))->toBe([
                'id', 'name', 'email', 'status', 'role', 'last_login_at', 'created_at', 'deleted_at',
            ]);
        } else {
            $response->assertNoContent();
        }

        $target->refresh();
        expect($target->status->value)->toBe($status)
            ->and($target->role->value)->toBe($role)
            ->and($target->trashed())->toBe($status === 'deleted')
            ->and($target->session_version)->toBe($version + 1)
            ->and(AuditEntry::count())->toBe(1);
    }

    $entry = AuditEntry::firstOrFail();
    expect($entry->actor_type)->toBe('user')
        ->and($entry->actor_user_id)->toBe($this->admin->id)
        ->and($entry->target_type)->toBe((new User)->getMorphClass())
        ->and($entry->target_id)->toBe($target->id)
        ->and($entry->action)->toBe($action)
        ->and($entry->metadata)->toEqual(['from' => $from, 'to' => $to])
        ->and($entry->ip_address)->toBe('192.0.2.25')
        ->and($entry->result)->toBe('success');
})->with([
    'deshabilitar' => ['PATCH', '/status', ['status' => 'disabled'], 'active', 'user', false, 'disabled', 'user', 'identity.user.disabled', 'active', 'disabled', 200],
    'habilitar' => ['PATCH', '/status', ['status' => 'active'], 'disabled', 'user', false, 'active', 'user', 'identity.user.enabled', 'disabled', 'active', 200],
    'conceder rol' => ['PATCH', '/role', ['role' => 'admin'], 'active', 'user', false, 'active', 'admin', 'identity.user.role_changed', 'user', 'admin', 200],
    'retirar rol' => ['PATCH', '/role', ['role' => 'user'], 'active', 'admin', false, 'active', 'user', 'identity.user.role_changed', 'admin', 'user', 200],
    'rol en deshabilitada' => ['PATCH', '/role', ['role' => 'admin'], 'disabled', 'user', false, 'disabled', 'admin', 'identity.user.role_changed', 'user', 'admin', 200],
    'eliminar activa' => ['DELETE', '', [], 'active', 'user', false, 'deleted', 'user', 'identity.user.deleted', 'active', 'deleted', 204],
    'eliminar deshabilitada' => ['DELETE', '', [], 'disabled', 'user', false, 'deleted', 'user', 'identity.user.deleted', 'disabled', 'deleted', 204],
    'restaurar' => ['POST', '/restore', [], 'active', 'admin', true, 'disabled', 'admin', 'identity.user.restored', 'deleted', 'disabled', 200],
]);

it('does not audit or invalidate a session when the requested value already exists', function (string $suffix, array $data) {
    $target = UserFactory::new()->create();
    $this->actingAs($this->admin, 'web')->withSession(['session_version' => $this->admin->session_version]);

    $method = $suffix === '/restore' ? 'POST' : 'PATCH';
    $this->json($method, '/api/v1/admin/users/'.$target->id.$suffix, $data)->assertOk();
    expect($target->fresh()->session_version)->toBe(0)->and(AuditEntry::count())->toBe(0);
})->with([
    ['/status', ['status' => 'active']],
    ['/role', ['role' => 'user']],
    ['/restore', []],
]);

it('validates status and role changes', function (string $suffix, array $data, string $field) {
    $target = UserFactory::new()->create();
    $this->actingAs($this->admin, 'web')->withSession(['session_version' => $this->admin->session_version]);

    $this->patchJson('/api/v1/admin/users/'.$target->id.$suffix, $data)
        ->assertUnprocessable()->assertJsonValidationErrors($field);
    expect($target->fresh()->session_version)->toBe(0)->and(AuditEntry::count())->toBe(0);
})->with([
    ['/status', [], 'status'],
    ['/status', ['status' => 'deleted'], 'status'],
    ['/status', ['status' => ['active']], 'status'],
    ['/role', [], 'role'],
    ['/role', ['role' => 'owner'], 'role'],
    ['/role', ['role' => ['admin']], 'role'],
]);

it('rejects status and role changes on deleted accounts', function (string $suffix, array $data) {
    $target = UserFactory::new()->create();
    $target->delete();
    $version = $target->session_version;
    $this->actingAs($this->admin, 'web')->withSession(['session_version' => $this->admin->session_version]);

    $this->patchJson('/api/v1/admin/users/'.$target->id.$suffix, $data)
        ->assertStatus(409)->assertJsonStructure(['message']);
    $target->refresh();
    expect($target->trashed())->toBeTrue()
        ->and($target->session_version)->toBe($version)
        ->and(AuditEntry::count())->toBe(0);
})->with([
    ['/status', ['status' => 'active']],
    ['/status', ['status' => 'disabled']],
    ['/role', ['role' => 'user']],
    ['/role', ['role' => 'admin']],
]);

it('protects the last valid administrator and ignores disabled and deleted administrators', function (string $method, string $suffix, array $data) {
    UserFactory::new()->admin()->disabled()->create();
    $deleted = UserFactory::new()->admin()->create();
    $deleted->delete();
    $this->actingAs($this->admin, 'web')->withSession(['session_version' => $this->admin->session_version]);

    $this->json($method, '/api/v1/admin/users/'.$this->admin->id.$suffix, $data)
        ->assertStatus(409)->assertExactJson(['message' => 'Debe quedar al menos un administrador activo y no eliminado.']);
    $this->admin->refresh();
    expect($this->admin->isActive())->toBeTrue()
        ->and($this->admin->role)->toBe(UserRole::ADMIN)
        ->and($this->admin->trashed())->toBeFalse()
        ->and($this->admin->session_version)->toBe(0)
        ->and(AuditEntry::count())->toBe(0);
})->with([
    ['PATCH', '/status', ['status' => 'disabled']],
    ['DELETE', '', []],
    ['PATCH', '/role', ['role' => 'user']],
]);

it('allows an administrator to act on themselves when another valid administrator remains', function (string $method, string $suffix, array $data, int $code) {
    $other = UserFactory::new()->admin()->create();
    $this->actingAs($this->admin, 'web')->withSession(['session_version' => $this->admin->session_version]);

    $this->json($method, '/api/v1/admin/users/'.$this->admin->id.$suffix, $data)->assertStatus($code);
    expect($other->fresh()->isActive())->toBeTrue()
        ->and($other->fresh()->role)->toBe(UserRole::ADMIN)
        ->and(AuditEntry::firstOrFail()->actor_user_id)->toBe($this->admin->id);
    $this->getJson('/api/v1/admin/users')->assertUnauthorized();
})->with([
    ['PATCH', '/status', ['status' => 'disabled'], 200],
    ['DELETE', '', [], 204],
    ['PATCH', '/role', ['role' => 'user'], 200],
]);

it('refuses restoration when a live account already uses the normalized email', function () {
    $target = UserFactory::new()->create(['email' => 'restore.collision@aether.local']);
    $target->delete();
    $replacement = UserFactory::new()->disabled()->create(['email' => 'RESTORE.COLLISION@AETHER.LOCAL']);
    $this->actingAs($this->admin, 'web')->withSession(['session_version' => $this->admin->session_version]);

    $this->postJson('/api/v1/admin/users/'.$target->id.'/restore')->assertStatus(409)
        ->assertExactJson(['message' => 'No se puede restaurar la cuenta: el correo electrónico ya está en uso.']);
    $target->refresh();
    expect($target->trashed())->toBeTrue()
        ->and($target->status)->toBe(UserStatus::DELETED)
        ->and($target->session_version)->toBe(1)
        ->and($replacement->fresh()->session_version)->toBe(0)
        ->and(AuditEntry::count())->toBe(0);
});

it('invalidates an affected open session after an api transition even if the account becomes active again', function (string $method, string $suffix, array $data) {
    $target = UserFactory::new()->create();
    // La sesión afectada conserva la versión anterior; la administración usa otra identidad.
    $oldVersion = $target->session_version;
    $this->actingAs($target, 'web')->withSession(['session_version' => $oldVersion]);
    $this->getJson('/api/v1/auth/me')->assertOk();
    // El guard sanctum conserva en memoria el usuario de la petición anterior dentro del mismo test.
    Auth::forgetGuards();
    $this->actingAs($this->admin, 'web')->withSession(['session_version' => $this->admin->session_version]);
    $this->json($method, '/api/v1/admin/users/'.$target->id.$suffix, $data)->assertOk();

    if ($suffix === '/status') {
        Auth::forgetGuards();
        $this->actingAs($target->fresh(), 'web')->withSession(['session_version' => $oldVersion]);
        $this->getJson('/api/v1/auth/me')->assertUnauthorized()->assertSessionMissing('session_version');
        Auth::forgetGuards();
        $this->actingAs($this->admin, 'web')->withSession(['session_version' => $this->admin->session_version]);
        $this->patchJson('/api/v1/admin/users/'.$target->id.'/status', ['status' => 'active'])->assertOk();
    }

    Auth::forgetGuards();
    $this->actingAs($target->fresh(), 'web')->withSession(['session_version' => $oldVersion]);
    $this->getJson('/api/v1/auth/me')->assertUnauthorized()->assertSessionMissing('session_version');
    $this->assertGuest('web');
})->with([
    ['PATCH', '/status', ['status' => 'disabled']],
    ['PATCH', '/role', ['role' => 'admin']],
]);

it('keeps a restored account disabled until explicitly enabled', function () {
    $target = UserFactory::new()->create(['password' => 'a-very-secure-password']);
    $target->delete();
    $this->actingAs($this->admin, 'web')->withSession(['session_version' => $this->admin->session_version]);
    $this->postJson('/api/v1/admin/users/'.$target->id.'/restore')->assertOk()
        ->assertJsonPath('user.status', 'disabled')->assertJsonPath('user.deleted_at', null);
    $this->postJson('/api/v1/auth/login', ['email' => $target->email, 'password' => 'a-very-secure-password'])
        ->assertUnprocessable();
    $this->patchJson('/api/v1/admin/users/'.$target->id.'/status', ['status' => 'active'])->assertOk();
    Auth::guard('web')->logout();
    $this->postJson('/api/v1/auth/login', ['email' => $target->email, 'password' => 'a-very-secure-password'])
        ->assertOk()->assertSessionHas('session_version', 3);
});
