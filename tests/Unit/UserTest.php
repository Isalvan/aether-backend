<?php

use Database\Factories\UserFactory;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Platform\Identity\Enums\UserRole;
use Platform\Identity\Enums\UserStatus;
use Platform\Identity\Models\User;

uses(RefreshDatabase::class);

it('creates a user with automatic uuidv7 primary key', function () {
    $user = UserFactory::new()->create();

    expect($user->id)->not()->toBeNull()
        ->and(Str::isUuid($user->id))->toBeTrue()
        ->and(substr($user->id, 14, 1))->toBe('7');
});

it('allows creating users without a password for google oauth', function () {
    $user = UserFactory::new()->withoutPassword()->create();

    expect($user->password)->toBeNull();
});

it('normalizes email to lowercase and trims surrounding whitespace', function () {
    $user = UserFactory::new()->create([
        'email' => '   TEST.USER@Domain.Com   ',
    ]);

    expect($user->email)->toBe('test.user@domain.com');
});

it('enforces email uniqueness case-insensitively at database level', function () {
    UserFactory::new()->create(['email' => 'unique@aether.local']);

    expect(fn () => UserFactory::new()->create(['email' => 'UNIQUE@AETHER.LOCAL']))
        ->toThrow(QueryException::class);
});

it('casts status and role to their respective backed enums', function () {
    $user = UserFactory::new()->create([
        'status' => UserStatus::ACTIVE,
        'role' => UserRole::ADMIN,
    ]);

    expect($user->status)->toBe(UserStatus::ACTIVE)
        ->and($user->role)->toBe(UserRole::ADMIN);
});

it('provides helper methods for account status checks', function () {
    $activeUser = UserFactory::new()->create(['status' => UserStatus::ACTIVE]);
    $disabledUser = UserFactory::new()->disabled()->create();
    $deletedUser = UserFactory::new()->create(['status' => UserStatus::DELETED]);

    expect($activeUser->isActive())->toBeTrue()
        ->and($disabledUser->isDisabled())->toBeTrue()
        ->and($deletedUser->isDeleted())->toBeTrue();
});

it('supports soft deletes without physically removing the record from database', function () {
    $user = UserFactory::new()->create();
    $userId = $user->id;

    $user->delete();

    expect(User::find($userId))->toBeNull()
        ->and(User::withTrashed()->find($userId))->not()->toBeNull()
        ->and(User::withTrashed()->find($userId)->trashed())->toBeTrue();
});
