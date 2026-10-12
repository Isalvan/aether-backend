<?php

use Database\Factories\ApplicationFactory;
use Database\Factories\UserApplicationFactory;
use Database\Factories\UserFactory;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('enforces catalog checks and uniqueness in PostgreSQL', function (string $field, mixed $value) {
    $application = ApplicationFactory::new()->create();
    expect(fn () => DB::transaction(fn () => DB::table('applications')->where('id', $application->id)->update([$field => $value])))
        ->toThrow(QueryException::class);
})->with([
    ['status', 'unknown'], ['availability', 'unknown'], ['key', 'Bad_key'], ['key', 'a'],
    ['public_config', '[]'],
]);

it('enforces unique keys and assignment pairs', function () {
    $application = ApplicationFactory::new()->create();
    expect(fn () => DB::transaction(fn () => ApplicationFactory::new()->create(['key' => $application->key])))
        ->toThrow(QueryException::class);
    $assignment = UserApplicationFactory::new()->create(['application_id' => $application->id]);
    expect(fn () => DB::transaction(fn () => UserApplicationFactory::new()->create([
        'application_id' => $assignment->application_id, 'user_id' => $assignment->user_id,
    ])))->toThrow(QueryException::class);
});

it('restricts physical deletion of users, grant actors and applications', function () {
    $actor = UserFactory::new()->admin()->create();
    $user = UserFactory::new()->create();
    $application = ApplicationFactory::new()->create();
    UserApplicationFactory::new()->create(['application_id' => $application->id, 'user_id' => $user->id, 'granted_at' => now(), 'granted_by_user_id' => $actor->id]);
    foreach ([['users', $user->id], ['users', $actor->id], ['applications', $application->id]] as [$table, $id]) {
        expect(fn () => DB::transaction(fn () => DB::table($table)->where('id', $id)->delete()))->toThrow(QueryException::class);
    }
});

it('requires existing foreign references', function (string $field) {
    $assignment = UserApplicationFactory::new()->create();
    expect(fn () => DB::transaction(fn () => DB::table('user_applications')->where('id', $assignment->id)->update([
        $field => (string) Str::uuid7(),
    ])))->toThrow(QueryException::class);
})->with(['user_id', 'application_id', 'granted_by_user_id']);

it('rejects changing an existing model key', function () {
    $application = ApplicationFactory::new()->create();
    expect(fn () => $application->forceFill(['key' => 'changed-key'])->save())->toThrow(LogicException::class);
    expect($application->fresh()->key)->not->toBe('changed-key');
});
