<?php

use Database\Factories\UserFactory;
use Illuminate\Console\Command;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Platform\Identity\Actions\DisableUser;
use Platform\Identity\Actions\EnableUser;
use Platform\Identity\Enums\UserStatus;

uses(RefreshDatabase::class);

it('disables and enables accounts idempotently using the current persisted state', function () {
    $user = UserFactory::new()->create();
    $staleUser = $user->fresh();

    $disabled = app(DisableUser::class)->execute($user);
    expect($disabled->status)->toBe(UserStatus::DISABLED)
        ->and($disabled->session_version)->toBe(1);

    $disabledAgain = app(DisableUser::class)->execute($staleUser);
    expect($disabledAgain->status)->toBe(UserStatus::DISABLED)
        ->and($disabledAgain->session_version)->toBe(1);

    $enabled = app(EnableUser::class)->execute($user);
    expect($enabled->status)->toBe(UserStatus::ACTIVE)
        ->and($enabled->session_version)->toBe(2);

    $enabledAgain = app(EnableUser::class)->execute($disabled);
    expect($enabledAgain->status)->toBe(UserStatus::ACTIVE)
        ->and($enabledAgain->session_version)->toBe(2)
        ->and($user->fresh()->session_version)->toBe(2);
});

it('does not change an already active account when enabling it', function () {
    $user = UserFactory::new()->create();

    expect(app(EnableUser::class)->execute($user)->session_version)->toBe(0)
        ->and($user->fresh()->status)->toBe(UserStatus::ACTIVE);
});

it('rejects account transitions for deleted accounts without changing their version', function (string $action, bool $softDelete) {
    $user = UserFactory::new()->create();

    if ($softDelete) {
        $user->delete();
    } else {
        $user->status = UserStatus::DELETED;
        $user->save();
    }

    $version = $user->session_version;
    expect(fn () => app($action)->execute($user))->toThrow(InvalidArgumentException::class);

    $user->refresh();
    expect($user->status)->toBe(UserStatus::DELETED)
        ->and($user->session_version)->toBe($version);
})->with([
    'disable soft deleted' => [DisableUser::class, true],
    'enable soft deleted' => [EnableUser::class, true],
    'disable deleted status' => [DisableUser::class, false],
    'enable deleted status' => [EnableUser::class, false],
]);

it('increments the persisted version when deleting and restoring a stale user model', function () {
    $user = UserFactory::new()->create();
    $staleUser = $user->fresh();
    app(DisableUser::class)->execute($user);
    app(EnableUser::class)->execute($user);

    $staleUser->delete();
    $staleUser->refresh();
    expect($staleUser->session_version)->toBe(3)
        ->and($staleUser->status)->toBe(UserStatus::DELETED);

    $staleUser->restore();
    expect($staleUser->fresh()->session_version)->toBe(4)
        ->and($staleUser->fresh()->status)->toBe(UserStatus::DISABLED);
});

it('disables and enables accounts through commands with normalized email and no personal output', function () {
    $user = UserFactory::new()->create(['email' => 'command@aether.local']);

    expect(Artisan::call('aether:user:disable', ['email' => '  COMMAND@AETHER.LOCAL  ']))
        ->toBe(Command::SUCCESS);
    expect(Artisan::output())->toContain('Cuenta deshabilitada correctamente.')
        ->not->toContain($user->email);
    expect($user->fresh()->status)->toBe(UserStatus::DISABLED)
        ->and($user->fresh()->session_version)->toBe(1);

    expect(Artisan::call('aether:user:disable', ['email' => $user->email]))->toBe(Command::SUCCESS);
    expect($user->fresh()->session_version)->toBe(1);

    expect(Artisan::call('aether:user:enable', ['email' => '  COMMAND@AETHER.LOCAL  ']))
        ->toBe(Command::SUCCESS);
    expect(Artisan::output())->toContain('Cuenta habilitada correctamente.')
        ->not->toContain($user->email);
    expect($user->fresh()->status)->toBe(UserStatus::ACTIVE)
        ->and($user->fresh()->session_version)->toBe(2);

    expect(Artisan::call('aether:user:enable', ['email' => $user->email]))->toBe(Command::SUCCESS);
    expect($user->fresh()->session_version)->toBe(2);
});

it('reports nonexistent accounts without exposing the email', function (string $command) {
    expect(Artisan::call($command, ['email' => 'missing@aether.local']))->toBe(Command::FAILURE);
    expect(Artisan::output())->toContain('La cuenta no existe.')
        ->not->toContain('missing@aether.local');
})->with(['aether:user:disable', 'aether:user:enable']);

it('rejects malformed email in account commands', function (string $command) {
    expect(Artisan::call($command, ['email' => 'invalid-email']))->toBe(Command::FAILURE);
    expect(Artisan::output())->toContain('El correo electrónico proporcionado no es válido.');
})->with(['aether:user:disable', 'aether:user:enable']);

it('rejects commands for deleted accounts', function (string $command, bool $softDelete) {
    $user = UserFactory::new()->create();

    if ($softDelete) {
        $user->delete();
    } else {
        $user->status = UserStatus::DELETED;
        $user->save();
    }

    $version = $user->session_version;
    expect(Artisan::call($command, ['email' => $user->email]))->toBe(Command::FAILURE);
    expect(Artisan::output())->toContain('cuenta eliminada.')
        ->not->toContain($user->email);

    $user->refresh();
    expect($user->status)->toBe(UserStatus::DELETED)
        ->and($user->session_version)->toBe($version);
})->with([
    'disable soft deleted' => ['aether:user:disable', true],
    'enable soft deleted' => ['aether:user:enable', true],
    'disable deleted status' => ['aether:user:disable', false],
    'enable deleted status' => ['aether:user:enable', false],
]);

it('targets the live account when a deleted account has the same email', function () {
    $deletedUser = UserFactory::new()->create(['email' => 'reused.command@aether.local']);
    $deletedUser->delete();
    $liveUser = UserFactory::new()->disabled()->create(['email' => $deletedUser->email]);

    expect(Artisan::call('aether:user:enable', ['email' => $liveUser->email]))->toBe(Command::SUCCESS);
    expect($liveUser->fresh()->status)->toBe(UserStatus::ACTIVE)
        ->and($liveUser->fresh()->session_version)->toBe(1);
    $deletedUser->refresh();
    expect($deletedUser->status)->toBe(UserStatus::DELETED)
        ->and($deletedUser->session_version)->toBe(1);
});
