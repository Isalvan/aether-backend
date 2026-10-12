<?php

use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Audit\Models\AuditEntry;
use Platform\Identity\Actions\ChangeUserRole;
use Platform\Identity\Actions\DeleteUser;
use Platform\Identity\Actions\DisableUser;
use Platform\Identity\Actions\EnableUser;
use Platform\Identity\Actions\RestoreUser;
use Platform\Identity\Enums\UserRole;
use Platform\Identity\Enums\UserStatus;
use Platform\Identity\Exceptions\LastAdminException;
use Platform\Identity\Models\User;

uses(RefreshDatabase::class);

it('rolls back each account transition when recording the audit fails', function (string $action, string $initialStatus, bool $deleted) {
    $user = UserFactory::new()->create(['status' => $initialStatus]);
    if ($deleted) {
        $user->delete();
    }
    $original = $user->fresh()->getAttributes();
    $this->mock(RecordAuditEntry::class, function (MockInterface $mock) {
        $mock->shouldReceive('execute')->once()->andThrow(new RuntimeException('Auditoría no disponible.'));
    });

    expect(fn () => $action === ChangeUserRole::class
        ? app($action)->execute($user, UserRole::ADMIN)
        : app($action)->execute($user))->toThrow(RuntimeException::class, 'Auditoría no disponible.');
    $user->refresh();
    expect($user->getAttributes())->toBe($original)->and(AuditEntry::count())->toBe(0);
})->with([
    [DisableUser::class, 'active', false],
    [EnableUser::class, 'disabled', false],
    [ChangeUserRole::class, 'active', false],
    [DeleteUser::class, 'active', false],
    [RestoreUser::class, 'active', true],
]);

it('uses persisted state for role deletion and restoration even with stale model instances', function () {
    $user = UserFactory::new()->create();
    $stale = $user->fresh();
    app(ChangeUserRole::class)->execute($user, UserRole::ADMIN);
    UserFactory::new()->admin()->create();
    app(ChangeUserRole::class)->execute($stale, UserRole::USER);
    expect($user->fresh()->role)->toBe(UserRole::USER)
        ->and($user->fresh()->session_version)->toBe(2);

    app(DeleteUser::class)->execute($stale);
    app(DeleteUser::class)->execute($user);
    $user->refresh();
    expect($user->status)->toBe(UserStatus::DELETED)->and($user->session_version)->toBe(3);

    app(RestoreUser::class)->execute($stale);
    app(RestoreUser::class)->execute($user);
    $user->refresh();
    expect($user->status)->toBe(UserStatus::DISABLED)
        ->and($user->trashed())->toBeFalse()
        ->and($user->session_version)->toBe(4)
        ->and(AuditEntry::count())->toBe(4);
});

it('rechecks the remaining administrator after another removal instead of trusting stale models', function (string $firstAction, string $secondAction) {
    $first = UserFactory::new()->admin()->create();
    $second = UserFactory::new()->admin()->create();
    $staleSecond = $second->fresh();
    if ($firstAction === ChangeUserRole::class) {
        app($firstAction)->execute($first, UserRole::USER);
    } else {
        app($firstAction)->execute($first);
    }

    expect(fn () => $secondAction === ChangeUserRole::class
        ? app($secondAction)->execute($staleSecond, UserRole::USER)
        : app($secondAction)->execute($staleSecond))->toThrow(LastAdminException::class);

    expect(User::where('role', UserRole::ADMIN)->where('status', UserStatus::ACTIVE)->count())->toBe(1)
        ->and($second->fresh()->session_version)->toBe(0)
        ->and(AuditEntry::count())->toBe(1);
})->with([
    [DisableUser::class, DisableUser::class],
    [DisableUser::class, DeleteUser::class],
    [DisableUser::class, ChangeUserRole::class],
    [DeleteUser::class, DisableUser::class],
    [DeleteUser::class, DeleteUser::class],
    [DeleteUser::class, ChangeUserRole::class],
    [ChangeUserRole::class, DisableUser::class],
    [ChangeUserRole::class, DeleteUser::class],
    [ChangeUserRole::class, ChangeUserRole::class],
]);

it('does not count restored administrators as valid until they are enabled', function () {
    $first = UserFactory::new()->admin()->create();
    $restored = UserFactory::new()->admin()->create();
    app(DeleteUser::class)->execute($restored);
    app(RestoreUser::class)->execute($restored);
    expect(fn () => app(DisableUser::class)->execute($first))->toThrow(LastAdminException::class);

    app(EnableUser::class)->execute($restored);
    app(DisableUser::class)->execute($first);
    expect($first->fresh()->isDisabled())->toBeTrue()
        ->and($restored->fresh()->isActive())->toBeTrue();
});

it('always restores soft deleted accounts disabled even when their status was inconsistent', function () {
    $user = UserFactory::new()->create();
    $user->delete();
    $user->forceFill(['status' => UserStatus::ACTIVE])->saveQuietly();
    $user->restore();

    expect($user->fresh()->isDisabled())->toBeTrue()->and($user->fresh()->session_version)->toBe(2);
});
