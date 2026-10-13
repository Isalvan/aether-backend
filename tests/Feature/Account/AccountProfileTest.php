<?php

use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Platform\Audit\Models\AuditEntry;

uses(RefreshDatabase::class);

function authenticateProfileUser($test, $user): void
{
    Auth::forgetGuards();
    $test->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
}

it('shows and updates only the authenticated account profile', function () {
    $user = UserFactory::new()->create(['name' => 'Nombre original']);
    $other = UserFactory::new()->create(['name' => 'Otra cuenta']);
    authenticateProfileUser($this, $user);

    $this->getJson('/api/v1/account/profile')->assertOk()
        ->assertJsonPath('data.id', $user->id)
        ->assertJsonPath('data.name', 'Nombre original')
        ->assertJsonPath('data.email', $user->email);
    $this->patchJson('/api/v1/account/profile', [
        'name' => '  Nombre nuevo  ', 'user_id' => $other->id, 'email' => 'cambio@example.com',
    ])->assertOk()->assertJsonPath('data.name', 'Nombre nuevo')->assertJsonPath('data.email', $user->email);

    expect($user->fresh()->name)->toBe('Nombre nuevo')
        ->and($other->fresh()->name)->toBe('Otra cuenta')
        ->and($other->fresh()->email)->not->toBe('cambio@example.com');
    $entry = AuditEntry::sole();
    expect($entry->action)->toBe('identity.user.profile_updated')
        ->and($entry->actor_user_id)->toBe($user->id)
        ->and($entry->metadata)->toBe([]);
});

it('does not audit an unchanged profile name', function () {
    $user = UserFactory::new()->create(['name' => 'Mismo nombre']);
    authenticateProfileUser($this, $user);

    $this->patchJson('/api/v1/account/profile', ['name' => '  Mismo nombre '])->assertOk();
    expect(AuditEntry::count())->toBe(0);
});

it('requires authentication for profile endpoints', function (string $method, string $url, array $body) {
    $this->json($method, $url, $body)->assertUnauthorized();
})->with([
    ['GET', '/api/v1/account/profile', []],
    ['PATCH', '/api/v1/account/profile', ['name' => 'Nombre']],
]);

it('rejects invalid profile names', function (mixed $name) {
    $user = UserFactory::new()->create(['name' => 'Sin cambios']);
    authenticateProfileUser($this, $user);

    $this->patchJson('/api/v1/account/profile', ['name' => $name])->assertUnprocessable()->assertJsonValidationErrors('name');
    expect($user->fresh()->name)->toBe('Sin cambios')->and(AuditEntry::count())->toBe(0);
})->with([
    'ausente' => [null],
    'vacío' => [''],
    'solo espacios' => ['   '],
    '121 caracteres recortados' => [' '.str_repeat('a', 121).' '],
    'salto de línea' => ["Nombre\nApellido"],
]);
