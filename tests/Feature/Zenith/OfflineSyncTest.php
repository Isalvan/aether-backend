<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Zenith\Routines\Models\Routine;

require_once __DIR__.'/Fixtures.php';
require_once __DIR__.'/WorkoutFixtures.php';

uses(RefreshDatabase::class);

it('repeating a routine creation with the same client_id returns the same routine', function () {
    loginZenith($this, zenithUser());
    $body = [...zenithDocument(), 'client_id' => 'offline-routine-1'];
    $first = $this->postJson('/api/v1/zenith/routines', $body)->assertCreated()->json('data');
    $again = $this->postJson('/api/v1/zenith/routines', $body)->assertSuccessful()->json('data');

    expect($again['id'])->toBe($first['id'])
        ->and(Routine::query()->count())->toBe(1);
});

it('rejects a malformed routine client_id', function () {
    loginZenith($this, zenithUser());
    $this->postJson('/api/v1/zenith/routines', [...zenithDocument(), 'client_id' => 'no vale/'])->assertUnprocessable();
});

it('lists deleted workouts since a moment, with their client_id', function () {
    loginZenith($this, zenithUser());
    $before = now()->subSecond()->utc()->format('Y-m-d\TH:i:s\Z');
    $workout = $this->postJson('/api/v1/zenith/workouts/log', [
        ...workoutDocument(), 'client_id' => 'phone-1', 'started_at' => '2026-10-11T10:00:00Z', 'completed_at' => '2026-10-11T11:00:00Z',
    ])->assertCreated()->json('data');
    $this->deleteJson('/api/v1/zenith/workouts/'.$workout['id'])->assertNoContent();

    $this->getJson('/api/v1/zenith/workouts/deleted?since='.urlencode($before))->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $workout['id'])
        ->assertJsonPath('data.0.client_id', 'phone-1');

    $later = now()->addMinute()->utc()->format('Y-m-d\TH:i:s\Z');
    $this->getJson('/api/v1/zenith/workouts/deleted?since='.urlencode($later))->assertOk()->assertJsonCount(0, 'data');
});

it('only shows the deletions of the account in session', function () {
    $owner = zenithUser();
    loginZenith($this, $owner);
    $workout = $this->postJson('/api/v1/zenith/workouts/log', [
        ...workoutDocument(), 'started_at' => '2026-10-11T10:00:00Z', 'completed_at' => '2026-10-11T11:00:00Z',
    ])->assertCreated()->json('data');
    $this->deleteJson('/api/v1/zenith/workouts/'.$workout['id'])->assertNoContent();

    loginZenith($this, zenithUser());
    $this->getJson('/api/v1/zenith/workouts/deleted?since=2020-01-01T00:00:00Z')->assertOk()->assertJsonCount(0, 'data');
});

it('requires a valid since', function () {
    loginZenith($this, zenithUser());
    $this->getJson('/api/v1/zenith/workouts/deleted')->assertUnprocessable();
    $this->getJson('/api/v1/zenith/workouts/deleted?since=ayer')->assertUnprocessable();
});
