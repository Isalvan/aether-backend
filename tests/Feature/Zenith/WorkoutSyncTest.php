<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Zenith\Workouts\Models\Workout;

require_once __DIR__.'/WorkoutFixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-13T12:00:00Z'));
});

it('lists complete documents with include=exercises and version data in summaries', function () {
    $user = zenithUser();
    $workout = fixtureWorkout($user);
    loginZenith($this, $user);
    $this->getJson('/api/v1/zenith/workouts')->assertOk()->assertJsonPath('data.0.id', $workout->id)
        ->assertJsonPath('data.0.version', 1)->assertJsonPath('data.0.routine_name', null)->assertJsonPath('data.0.client_id', null)
        ->assertJsonPath('data.0.updated_at', $workout->updated_at->toISOString())->assertJsonMissingPath('data.0.exercises.0');
    $full = $this->getJson('/api/v1/zenith/workouts?include=exercises&per_page=100')->assertOk()->json('data.0');
    $show = $this->getJson('/api/v1/zenith/workouts/'.$workout->id)->assertOk()->json('data');
    expect($full)->toEqual($show)->and($full['exercises'][0]['sets'])->toHaveCount(2);
    $this->getJson('/api/v1/zenith/workouts?include=sets')->assertUnprocessable()->assertJsonValidationErrors('include');
});

it('filters by updated_since', function () {
    $user = zenithUser();
    $old = fixtureWorkout($user);
    $this->travelTo(CarbonImmutable::parse('2026-10-13T13:00:00Z'));
    $new = fixtureWorkout($user, [...workoutDocument(), 'started_at' => '2026-10-13T09:00:00Z', 'completed_at' => '2026-10-13T10:00:00Z']);
    loginZenith($this, $user);
    $ids = $this->getJson('/api/v1/zenith/workouts?updated_since='.urlencode('2026-10-13T12:30:00Z'))->assertOk()->json('data.*.id');
    expect($ids)->toBe([$new->id])->and($ids)->not->toContain($old->id);
    $this->getJson('/api/v1/zenith/workouts?updated_since=ayer')->assertUnprocessable()->assertJsonValidationErrors('updated_since');
});

it('does not duplicate a logged workout or cardio retried with the same client_id', function () {
    $user = zenithUser();
    loginZenith($this, $user);
    $body = [...workoutDocument(), 'client_id' => 'Abc_123-xyz', 'routine_name' => '  Empuje  '];
    $first = $this->postJson('/api/v1/zenith/workouts/log', $body)->assertCreated()
        ->assertJsonPath('data.client_id', 'Abc_123-xyz')->assertJsonPath('data.routine_name', 'Empuje')->json('data');
    $this->postJson('/api/v1/zenith/workouts/log', [...$body, 'name' => 'Otro nombre'])->assertOk()
        ->assertJsonPath('data.id', $first['id'])->assertJsonPath('data.name', $first['name']);
    expect(Workout::query()->where('user_id', $user->id)->count())->toBe(1);

    $cardio = ['activity_type' => 'running', 'started_at' => '2026-10-12T18:00:00Z', 'duration_seconds' => 1800, 'client_id' => 'cardio-1'];
    $id = $this->postJson('/api/v1/zenith/workouts/cardio', $cardio)->assertCreated()->json('data.id');
    $this->postJson('/api/v1/zenith/workouts/cardio', $cardio)->assertOk()->assertJsonPath('data.id', $id);
    expect(Workout::query()->where('user_id', $user->id)->count())->toBe(2);

    // Another account may use the same client_id.
    $other = zenithUser();
    loginZenith($this, $other);
    $this->postJson('/api/v1/zenith/workouts/log', $body)->assertCreated();
    $this->postJson('/api/v1/zenith/workouts/log', [...$body, 'client_id' => 'no valido'])->assertUnprocessable()->assertJsonValidationErrors('client_id');
    $this->postJson('/api/v1/zenith/workouts/log', [...$body, 'client_id' => str_repeat('a', 129)])->assertUnprocessable()->assertJsonValidationErrors('client_id');
});

it('defaults routine_name to the routine name and keeps it when the routine is renamed', function () {
    $user = zenithUser();
    $routine = fixtureZenithRoutine($user);
    loginZenith($this, $user);
    $id = $this->postJson('/api/v1/zenith/workouts/log', [...workoutDocument(), 'routine_id' => $routine->id])->assertCreated()
        ->assertJsonPath('data.routine_id', $routine->id)->assertJsonPath('data.routine_name', $routine->name)->json('data.id');
    $routine->forceFill(['name' => 'Nombre nuevo'])->save();
    $this->getJson('/api/v1/zenith/workouts/'.$id)->assertJsonPath('data.routine_name', 'Rutina de prueba');
});

it('changes the end of a completed workout on replacement', function () {
    $user = zenithUser();
    $workout = fixtureWorkout($user);
    loginZenith($this, $user);
    $body = workoutReplacement($workout->payload());
    $this->putJson('/api/v1/zenith/workouts/'.$workout->id, [...$body, 'completed_at' => '2026-10-12T11:30:00Z', 'routine_name' => 'Pierna'])->assertOk()
        ->assertJsonPath('data.completed_at', '2026-10-12T11:30:00.000000Z')->assertJsonPath('data.duration_seconds', 5400)
        ->assertJsonPath('data.routine_name', 'Pierna')->assertJsonPath('data.version', 2);
    // Both ends can move together, even past the previous end.
    $this->putJson('/api/v1/zenith/workouts/'.$workout->id, [...$body, 'version' => 2, 'started_at' => '2026-10-12T14:00:00Z', 'completed_at' => '2026-10-12T15:00:00Z'])->assertOk()
        ->assertJsonPath('data.started_at', '2026-10-12T14:00:00.000000Z')->assertJsonPath('data.completed_at', '2026-10-12T15:00:00.000000Z')
        ->assertJsonPath('data.routine_name', 'Pierna');
    $this->putJson('/api/v1/zenith/workouts/'.$workout->id, [...$body, 'version' => 3, 'completed_at' => '2026-10-12T09:00:00Z'])->assertUnprocessable()->assertJsonValidationErrors('completed_at');
    $this->putJson('/api/v1/zenith/workouts/'.$workout->id, [...$body, 'version' => 3, 'completed_at' => '2026-10-13T13:00:00Z'])->assertUnprocessable()->assertJsonValidationErrors('completed_at');
    expect($workout->fresh()->version)->toBe(3);
});

it('ignores completed_at on a workout in progress', function () {
    loginZenith($this, zenithUser());
    $resource = $this->postJson('/api/v1/zenith/workouts')->assertCreated()->json('data');
    $this->putJson('/api/v1/zenith/workouts/'.$resource['id'], ['name' => 'X', 'version' => 1, 'exercises' => [], 'completed_at' => '2026-10-13T12:00:00Z'])
        ->assertOk()->assertJsonPath('data.status', 'in_progress')->assertJsonPath('data.completed_at', null);
});

it('corrects a cardio session older than the in-progress window', function () {
    loginZenith($this, zenithUser());
    $body = ['activity_type' => 'running', 'started_at' => '2026-09-01T10:00:00Z', 'duration_seconds' => 1800];
    $id = $this->postJson('/api/v1/zenith/workouts/cardio', $body)->assertCreated()->json('data.id');
    $this->putJson('/api/v1/zenith/workouts/'.$id.'/cardio', [...$body, 'version' => 1, 'duration_seconds' => 2400])->assertOk()
        ->assertJsonPath('data.duration_seconds', 2400)->assertJsonPath('data.local_date', '2026-09-01');
});
