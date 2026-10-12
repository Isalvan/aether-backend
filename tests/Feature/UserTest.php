<?php

use Database\Factories\UserFactory;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

it('supports soft deletes without physically removing the record from database and updates status to deleted', function () {
    $user = UserFactory::new()->create();
    $userId = $user->id;

    expect($user->status)->toBe(UserStatus::ACTIVE);

    $user->delete();

    $softDeletedUser = User::withTrashed()->find($userId);

    expect(User::find($userId))->toBeNull()
        ->and($softDeletedUser)->not()->toBeNull()
        ->and($softDeletedUser->trashed())->toBeTrue()
        ->and($softDeletedUser->status)->toBe(UserStatus::DELETED)
        ->and($softDeletedUser->isDeleted())->toBeTrue();
});

it('enforces email uniqueness including surrounding spaces at PostgreSQL database level', function () {
    UserFactory::new()->create(['email' => 'user@mail.com']);

    expect(fn () => DB::table('users')->insert([
        'id' => (string) Str::uuid7(),
        'name' => 'Duplicate Test',
        'email' => '  USER@MAIL.COM  ',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('allows explicit email reuse after soft deleting the previous account', function () {
    $deletedUser = UserFactory::new()->create(['email' => 'reusable@aether.local']);
    $deletedUser->delete();

    $replacement = UserFactory::new()->create(['email' => 'REUSABLE@AETHER.LOCAL']);

    expect($replacement->email)->toBe('reusable@aether.local')
        ->and(User::withTrashed()->where('email', 'reusable@aether.local')->count())->toBe(2);
});

it('enforces check constraints for status and role at PostgreSQL database level', function () {
    expect(fn () => DB::table('users')->insert([
        'id' => (string) Str::uuid7(),
        'name' => 'Invalid Status',
        'email' => 'invalidstatus@mail.com',
        'status' => 'invalid_status_value',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    expect(fn () => DB::table('users')->insert([
        'id' => (string) Str::uuid7(),
        'name' => 'Invalid Role',
        'email' => 'invalidrole@mail.com',
        'role' => 'super_god_role',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});
