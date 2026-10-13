<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Platform\Identity\Enums\UserRole;
use Zenith\BodyWeight\Actions\PutBodyWeight;
use Zenith\BodyWeight\Models\BodyWeightEntry;
use Zenith\Routines\Models\Routine;
use Zenith\Settings\Models\UserSettings;

require_once __DIR__.'/Fixtures.php';

uses(RefreshDatabase::class);

dataset('zenith endpoints', [
    ['GET', 'settings'], ['PUT', 'settings'],
    ['GET', 'exercises'], ['POST', 'exercises'],
    ['GET', 'exercises/019a0000-0000-7000-8000-000000000001'],
    ['PATCH', 'exercises/019a0000-0000-7000-8000-000000000001'],
    ['DELETE', 'exercises/019a0000-0000-7000-8000-000000000001'],
    ['GET', 'routines'], ['POST', 'routines'],
    ['GET', 'routines/019a0000-0000-7000-8000-000000000001'],
    ['PUT', 'routines/019a0000-0000-7000-8000-000000000001'],
    ['PATCH', 'routines/019a0000-0000-7000-8000-000000000001'],
    ['DELETE', 'routines/019a0000-0000-7000-8000-000000000001'],
    ['POST', 'routines/019a0000-0000-7000-8000-000000000001/duplicate'],
    ['GET', 'body-weight'], ['GET', 'body-weight/summary'],
    ['PUT', 'body-weight/2026-01-01'], ['DELETE', 'body-weight/2026-01-01'],
]);

it('requires a session for every Zenith endpoint', function (string $method, string $path) {
    $this->json($method, '/api/v1/zenith/'.$path, [])->assertUnauthorized();
})->with('zenith endpoints');

it('requires enabled Zenith even for administrators', function (string $method, string $path, UserRole $role) {
    loginZenith($this, userWithoutZenith(['role' => $role]));
    $this->json($method, '/api/v1/zenith/'.$path, [])->assertForbidden();
})->with('zenith endpoints')->with([UserRole::USER, UserRole::ADMIN]);

it('returns identical missing and foreign exercise responses for every verb', function (string $method, UserRole $role) {
    $user = zenithUser(['role' => $role]);
    $exercise = customZenithExercise(zenithUser());
    $before = $exercise->fresh()->getAttributes();
    loginZenith($this, $user);
    $missing = $this->json($method, '/api/v1/zenith/exercises/'.Str::uuid7(), [])->assertNotFound()->json();
    $foreign = $this->json($method, '/api/v1/zenith/exercises/'.$exercise->id, [])->assertNotFound()->json();
    expect($foreign)->toEqual($missing)->and($exercise->fresh()->getAttributes())->toEqual($before);
    $this->getJson('/api/v1/zenith/exercises?scope=custom&status=all')->assertOk()->assertJsonCount(0, 'data');
})->with(['GET', 'PATCH', 'DELETE'])->with([UserRole::USER, UserRole::ADMIN]);

it('returns identical missing and foreign routine responses for every verb', function (string $method, string $suffix, UserRole $role) {
    $user = zenithUser(['role' => $role]);
    $routine = fixtureZenithRoutine(zenithUser());
    $before = $routine->fresh()->getAttributes();
    loginZenith($this, $user);
    $missing = $this->json($method, '/api/v1/zenith/routines/'.Str::uuid7().$suffix, [])->assertNotFound()->json();
    $foreign = $this->json($method, '/api/v1/zenith/routines/'.$routine->id.$suffix, [])->assertNotFound()->json();
    expect($foreign)->toEqual($missing)->and($routine->fresh()->getAttributes())->toEqual($before);
    $this->getJson('/api/v1/zenith/routines?status=all')->assertOk()->assertJsonCount(0, 'data');
})->with([['GET', ''], ['PUT', ''], ['PATCH', ''], ['DELETE', ''], ['POST', '/duplicate']])->with([UserRole::USER, UserRole::ADMIN]);

it('isolates settings and each body weight operation for regular accounts and administrators', function (UserRole $role) {
    $user = zenithUser(['role' => $role]);
    $other = zenithUser();
    $settings = new UserSettings(['weight_unit' => 'lb', 'target_weight_kg' => 65]);
    $settings->user_id = $other->id;
    $settings->save();
    $entry = app(PutBodyWeight::class)->execute($other, '2026-01-01', ['weight_kg' => 80]);
    $before = $entry->fresh()->getAttributes();
    loginZenith($this, $user);
    $this->getJson('/api/v1/zenith/settings')->assertOk()->assertJsonPath('data.weight_unit', 'kg')->assertJsonPath('data.target_weight_kg', null);
    $this->putJson('/api/v1/zenith/settings', ['weight_unit' => 'kg', 'user_id' => $other->id])->assertOk();
    expect($settings->fresh()->getAttribute('weight_unit'))->toBe('lb');
    $this->getJson('/api/v1/zenith/body-weight')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/zenith/body-weight/summary')->assertOk()->assertJsonPath('data.count', 0);
    $missing = $this->deleteJson('/api/v1/zenith/body-weight/2026-01-02')->assertNotFound()->json();
    $foreign = $this->deleteJson('/api/v1/zenith/body-weight/2026-01-01')->assertNotFound()->json();
    expect($foreign)->toEqual($missing);
    // The date identifies a day in the current account, so PUT creates the current account's entry.
    $this->putJson('/api/v1/zenith/body-weight/2026-01-01', ['weight_kg' => 72, 'user_id' => $other->id])->assertCreated();
    expect($entry->fresh()->getAttributes())->toEqual($before)
        ->and(BodyWeightEntry::query()->where('user_id', $user->id)->count())->toBe(1);
    $this->deleteJson('/api/v1/zenith/body-weight/2026-01-01')->assertNoContent();
    expect($entry->fresh()->getAttributes())->toEqual($before);
})->with([UserRole::USER, UserRole::ADMIN]);

it('reports the same field error for a foreign and missing exercise in a body', function (string $method, UserRole $role) {
    $user = zenithUser(['role' => $role]);
    $foreign = customZenithExercise(zenithUser());
    $routine = fixtureZenithRoutine($user);
    loginZenith($this, $user);
    $url = '/api/v1/zenith/routines'.($method === 'PUT' ? '/'.$routine->id : '');
    $body = zenithDocument($foreign->id);
    $body['version'] = 1;
    $foreignError = $this->json($method, $url, $body)->assertUnprocessable()->assertJsonValidationErrors('slots.0.options.0')->json();
    $body['slots'][0]['options'] = [(string) Str::uuid7()];
    $body['slots'][1]['options'] = [(string) Str::uuid7()];
    $missingError = $this->json($method, $url, $body)->assertUnprocessable()->assertJsonValidationErrors('slots.0.options.0')->json();
    expect($foreignError)->toEqual($missingError)->and(Routine::query()->where('user_id', $user->id)->count())->toBe(1);
})->with(['POST', 'PUT'])->with([UserRole::USER, UserRole::ADMIN]);

it('treats malformed resource ids as missing without PostgreSQL type errors', function (string $path) {
    loginZenith($this, zenithUser());
    $this->getJson('/api/v1/zenith/'.$path.'/not-a-uuid')->assertNotFound();
})->with(['exercises', 'routines']);
