<?php

use Database\Factories\UserFactory;
use Illuminate\Console\Command;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Platform\Audit\Models\AuditEntry;
use Platform\Identity\Enums\UserRole;
use Platform\Identity\Enums\UserStatus;
use Platform\Identity\Models\User;

uses(RefreshDatabase::class);

it('bootstraps the first administrator without creating accounts and audits as system', function () {
    $user = UserFactory::new()->create(['email' => 'bootstrap@aether.local']);

    for ($attempt = 0; $attempt < 2; $attempt++) {
        expect(Artisan::call('aether:admin:grant', ['email' => '  BOOTSTRAP@AETHER.LOCAL  ']))->toBe(Command::SUCCESS);
        expect(Artisan::output())->toContain('Rol de administrador concedido correctamente.')
            ->not->toContain($user->email);
        expect($user->fresh()->role)->toBe(UserRole::ADMIN)
            ->and($user->fresh()->status)->toBe(UserStatus::ACTIVE)
            ->and($user->fresh()->session_version)->toBe(1)
            ->and(User::count())->toBe(1)
            ->and(AuditEntry::count())->toBe(1);
    }

    $entry = AuditEntry::firstOrFail();
    expect($entry->actor_type)->toBe('system')
        ->and($entry->actor_user_id)->toBeNull()
        ->and($entry->target_id)->toBe($user->id)
        ->and($entry->target_type)->toBe($user->getMorphClass())
        ->and($entry->action)->toBe('identity.user.role_changed')
        ->and($entry->metadata)->toEqual(['from' => 'user', 'to' => 'admin'])
        ->and($entry->ip_address)->toBeNull()
        ->and($entry->result)->toBe('success');
});

it('revokes an administrator idempotently when another valid administrator remains', function () {
    UserFactory::new()->admin()->create();
    $user = UserFactory::new()->admin()->create(['email' => 'revoke@aether.local']);

    for ($attempt = 0; $attempt < 2; $attempt++) {
        expect(Artisan::call('aether:admin:revoke', ['email' => '  REVOKE@AETHER.LOCAL  ']))->toBe(Command::SUCCESS);
        expect(Artisan::output())->toContain('Rol de administrador retirado correctamente.')
            ->not->toContain($user->email);
        expect($user->fresh()->role)->toBe(UserRole::USER)
            ->and($user->fresh()->session_version)->toBe(1)
            ->and(AuditEntry::count())->toBe(1);
    }

    $entry = AuditEntry::firstOrFail();
    expect($entry->actor_type)->toBe('system')
        ->and($entry->actor_user_id)->toBeNull()
        ->and($entry->target_id)->toBe($user->id)
        ->and($entry->action)->toBe('identity.user.role_changed')
        ->and($entry->metadata)->toEqual(['from' => 'admin', 'to' => 'user'])
        ->and($entry->ip_address)->toBeNull();
});

it('does not change an active user when revoking a role they do not have', function () {
    $user = UserFactory::new()->create();
    expect(Artisan::call('aether:admin:revoke', ['email' => $user->email]))->toBe(Command::SUCCESS)
        ->and($user->fresh()->session_version)->toBe(0)
        ->and(AuditEntry::count())->toBe(0);
});

it('rejects missing accounts and malformed email without exposing personal input', function (string $command) {
    expect(Artisan::call($command, ['email' => 'missing.admin@aether.local']))->toBe(Command::FAILURE);
    expect(Artisan::output())->toContain('La cuenta no existe.')->not->toContain('missing.admin@aether.local');
    expect(Artisan::call($command, ['email' => 'invalid-email']))->toBe(Command::FAILURE);
    expect(Artisan::output())->toContain('El correo electrónico proporcionado no es válido.')
        ->not->toContain('invalid-email');
    expect(User::count())->toBe(0)->and(AuditEntry::count())->toBe(0);
})->with(['aether:admin:grant', 'aether:admin:revoke']);

it('rejects inactive accounts in administrator commands', function (string $command, string $status, bool $deleted) {
    $user = UserFactory::new()->create(['status' => $status]);
    if ($deleted) {
        $user->delete();
    }
    $version = $user->session_version;

    expect(Artisan::call($command, ['email' => $user->email]))->toBe(Command::FAILURE);
    expect(Artisan::output())->toContain($status === 'disabled' ? 'cuenta activa.' : 'cuenta eliminada.')
        ->not->toContain($user->email);
    $user->refresh();
    expect($user->role)->toBe(UserRole::USER)
        ->and($user->session_version)->toBe($version)
        ->and(AuditEntry::count())->toBe(0);
})->with([
    ['aether:admin:grant', 'disabled', false],
    ['aether:admin:revoke', 'disabled', false],
    ['aether:admin:grant', 'deleted', false],
    ['aether:admin:revoke', 'deleted', false],
    ['aether:admin:grant', 'active', true],
    ['aether:admin:revoke', 'active', true],
]);

it('protects the last valid administrator through revoke and the existing disable command', function (string $command) {
    $user = UserFactory::new()->admin()->create();
    UserFactory::new()->admin()->disabled()->create();
    $deleted = UserFactory::new()->admin()->create();
    $deleted->delete();

    expect(Artisan::call($command, ['email' => $user->email]))->toBe(Command::FAILURE);
    expect(Artisan::output())->toContain('Debe quedar al menos un administrador activo y no eliminado.')
        ->not->toContain($user->email);
    expect($user->fresh()->role)->toBe(UserRole::ADMIN)
        ->and($user->fresh()->status)->toBe(UserStatus::ACTIVE)
        ->and($user->fresh()->session_version)->toBe(0)
        ->and(AuditEntry::count())->toBe(0);
})->with(['aether:admin:revoke', 'aether:user:disable']);

it('allows disabling one of two valid administrators through the existing command with system audit', function () {
    UserFactory::new()->admin()->create();
    $user = UserFactory::new()->admin()->create();

    expect(Artisan::call('aether:user:disable', ['email' => $user->email]))->toBe(Command::SUCCESS)
        ->and($user->fresh()->status)->toBe(UserStatus::DISABLED)
        ->and($user->fresh()->session_version)->toBe(1)
        ->and(AuditEntry::count())->toBe(1);
    $entry = AuditEntry::firstOrFail();
    expect($entry->actor_type)->toBe('system')
        ->and($entry->actor_user_id)->toBeNull()
        ->and($entry->target_id)->toBe($user->id)
        ->and($entry->action)->toBe('identity.user.disabled');
});

it('audits enabling through the existing command as system without duplicating an idempotent request', function () {
    $user = UserFactory::new()->disabled()->create();

    for ($attempt = 0; $attempt < 2; $attempt++) {
        expect(Artisan::call('aether:user:enable', ['email' => $user->email]))->toBe(Command::SUCCESS)
            ->and($user->fresh()->session_version)->toBe(1)
            ->and(AuditEntry::count())->toBe(1);
    }
    $entry = AuditEntry::firstOrFail();
    expect($entry->actor_type)->toBe('system')
        ->and($entry->actor_user_id)->toBeNull()
        ->and($entry->target_id)->toBe($user->id)
        ->and($entry->action)->toBe('identity.user.enabled');
});

it('targets the live account when a deleted account has the same email in administrator commands', function () {
    UserFactory::new()->admin()->create();
    $deleted = UserFactory::new()->create(['email' => 'reused.admin@aether.local']);
    $deleted->delete();
    $live = UserFactory::new()->create(['email' => $deleted->email]);

    expect(Artisan::call('aether:admin:grant', ['email' => $live->email]))->toBe(Command::SUCCESS)
        ->and($live->fresh()->role)->toBe(UserRole::ADMIN)
        ->and(Artisan::call('aether:admin:revoke', ['email' => $live->email]))->toBe(Command::SUCCESS)
        ->and($live->fresh()->role)->toBe(UserRole::USER);
    $deleted->refresh();
    expect($deleted->status)->toBe(UserStatus::DELETED)
        ->and($deleted->role)->toBe(UserRole::USER)
        ->and($deleted->session_version)->toBe(1)
        ->and(AuditEntry::where('target_id', $live->id)->count())->toBe(2)
        ->and(AuditEntry::where('target_id', $deleted->id)->count())->toBe(0);
});
