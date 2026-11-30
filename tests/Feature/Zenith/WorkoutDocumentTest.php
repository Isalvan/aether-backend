<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Zenith\Workouts\Models\Workout;

require_once __DIR__.'/WorkoutFixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-13T12:00:00Z'));
});

it('ignores protected header, snapshot, linkage, drop and audit fields during replacement', function () {
    $user = zenithUser();
    $workout = fixtureWorkout($user);
    loginZenith($this, $user);
    $resource = $workout->payload();
    $fake = (string) Str::uuid7();
    $body = workoutReplacement($resource);
    $body += ['id' => $fake, 'user_id' => $fake, 'status' => 'cancelled', 'session_type' => 'cardio', 'effort_scale' => 'rir', 'local_date' => '1900-01-01', 'cancelled_at' => '1900-01-01', 'created_at' => '1900-01-01', 'updated_at' => '1900-01-01'];
    $body['exercises'][0] += ['user_id' => $fake, 'workout_id' => $fake, 'exercise_name_snapshot' => 'Falso', 'muscle_code_snapshot' => 'legs', 'equipment_code_snapshot' => 'machine'];
    $body['exercises'][0]['position'] = 99;
    $body['exercises'][0]['routine_slot_id'] = $fake;
    $body['exercises'][0]['sets'][1]['routine_set_id'] = $fake;
    $body['exercises'][0]['sets'][1]['position'] = 99;
    $body['exercises'][0]['sets'][1]['drops'][0] += ['parent_set_id' => $fake, 'workout_exercise_id' => $fake, 'completed_at' => '1900-01-01', 'set_type' => 'W', 'set_kind' => 'dropset'];
    $this->putJson('/api/v1/zenith/workouts/'.$workout->id, $body)->assertOk()->assertJsonPath('data.id', $workout->id)
        ->assertJsonPath('data.status', 'completed')->assertJsonPath('data.version', 2)->assertJsonPath('data.session_type', 'strength')
        ->assertJsonPath('data.local_date', $resource['local_date'])->assertJsonPath('data.effort_scale', 'rpe')
        ->assertJsonPath('data.completed_at', $resource['completed_at'])->assertJsonPath('data.exercises.0.name', $resource['exercises'][0]['name'])
        ->assertJsonPath('data.exercises.0.position', 0)->assertJsonPath('data.exercises.0.routine_slot_id', null)
        ->assertJsonPath('data.exercises.0.sets.1.routine_set_id', null)->assertJsonMissingPath('data.exercises.0.sets.1.drops.0.completed_at');
    expect($workout->fresh()->user_id)->toBe($user->id);
});

it('rejects repeated ids and ids from the wrong parent even in the same workout', function () {
    $user = zenithUser();
    $document = workoutDocument();
    $document['exercises'][] = $document['exercises'][0];
    $workout = fixtureWorkout($user, $document);
    loginZenith($this, $user);
    $resource = $workout->payload();
    $body = workoutReplacement($resource);
    $body['exercises'][1]['id'] = $body['exercises'][0]['id'];
    $this->putJson('/api/v1/zenith/workouts/'.$workout->id, $body)->assertUnprocessable()->assertJsonValidationErrors('exercises.1.id');
    $body = workoutReplacement($resource);
    $body['exercises'][0]['sets'][1]['id'] = $body['exercises'][0]['sets'][0]['id'];
    $this->putJson('/api/v1/zenith/workouts/'.$workout->id, $body)->assertUnprocessable()->assertJsonValidationErrors('exercises.0.sets.1.id');
    $body = workoutReplacement($resource);
    $body['exercises'][0]['sets'][0]['id'] = $body['exercises'][1]['sets'][0]['id'];
    $this->putJson('/api/v1/zenith/workouts/'.$workout->id, $body)->assertUnprocessable()->assertJsonValidationErrors('exercises.0.sets.0.id');
    $body = workoutReplacement($resource);
    $body['exercises'][0]['sets'][1]['drops'][1]['id'] = $body['exercises'][0]['sets'][1]['drops'][0]['id'];
    $this->putJson('/api/v1/zenith/workouts/'.$workout->id, $body)->assertUnprocessable()->assertJsonValidationErrors('exercises.0.sets.1.drops.1.id');
    $body = workoutReplacement($resource);
    $body['exercises'][0]['sets'][1]['drops'][0]['id'] = $body['exercises'][1]['sets'][1]['drops'][0]['id'];
    $this->putJson('/api/v1/zenith/workouts/'.$workout->id, $body)->assertUnprocessable()->assertJsonValidationErrors('exercises.0.sets.1.drops.0.id');
    expect($workout->fresh()->version)->toBe(1);
});

it('preserves partially recorded drops and removes only drops without performed data', function () {
    loginZenith($this, zenithUser());
    $body = workoutDocument(null, [['set_type' => 'F', 'set_kind' => 'dropset', 'weight_kg' => 10, 'reps' => 1, 'drops' => [
        ['weight_kg' => 5], ['rpe' => 8], ['target_rpe' => 9], [],
    ]]]);
    $this->postJson('/api/v1/zenith/workouts/log', $body)->assertCreated()->assertJsonCount(2, 'data.exercises.0.sets.0.drops')
        ->assertJsonPath('data.exercises.0.sets.0.drops.0.position', 0)->assertJsonPath('data.exercises.0.sets.0.drops.1.position', 1)
        ->assertJsonPath('data.total_volume_kg', 10);
});

it('supports zero weight, maximum reps, zero effort, empty exercises and completed-history corrections', function () {
    loginZenith($this, zenithUser());
    $resource = $this->postJson('/api/v1/zenith/workouts/log', workoutDocument(null, [['set_type' => 'R', 'set_kind' => 'normal', 'weight_kg' => 0, 'reps' => 1000, 'rpe' => 0, 'target_rpe' => 0]]))->assertCreated()
        ->assertJsonPath('data.completed_sets_count', 1)->assertJsonPath('data.total_volume_kg', 0)->json('data');
    $this->getJson('/api/v1/zenith/personal-bests')->assertJsonCount(0, 'data');
    $body = workoutReplacement($resource);
    $body['exercises'] = [];
    // Una sesión terminada no puede quedarse sin series: se rechaza y no cambia nada.
    $this->putJson('/api/v1/zenith/workouts/'.$resource['id'], $body)->assertUnprocessable()->assertJsonValidationErrors('exercises');
    $this->getJson('/api/v1/zenith/workouts/'.$resource['id'])->assertJsonPath('data.version', $resource['version'])->assertJsonPath('data.status', 'completed');
});

it('enforces required version and structured arrays and rejects log documents with existing ids', function () {
    $user = zenithUser();
    $workout = fixtureWorkout($user);
    loginZenith($this, $user);
    $resource = $workout->payload();
    $body = workoutReplacement($resource);
    unset($body['version']);
    $this->putJson('/api/v1/zenith/workouts/'.$workout->id, $body)->assertUnprocessable()->assertJsonValidationErrors('version');
    $this->postJson('/api/v1/zenith/workouts/log', ['name' => 'Prueba', 'started_at' => '2026-10-12T10:00:00Z', 'completed_at' => '2026-10-12T11:00:00Z'])->assertUnprocessable()->assertJsonValidationErrors('exercises');
    $body = workoutDocument();
    $body['exercises'][0]['sets'] = ['a' => $body['exercises'][0]['sets'][0]];
    $this->postJson('/api/v1/zenith/workouts/log', $body)->assertUnprocessable()->assertJsonValidationErrors('exercises.0.sets');
    $body = workoutDocument();
    $body['exercises'][0]['id'] = $resource['exercises'][0]['id'];
    $this->postJson('/api/v1/zenith/workouts/log', $body)->assertUnprocessable()->assertJsonValidationErrors('exercises.0.id');
});

it('rejects an oversized routine preload without creating a session', function () {
    $user = zenithUser();
    $routine = fixtureZenithRoutine($user);
    loginZenith($this, $user);
    config(['zenith.max_exercises_per_workout' => 1]);
    $this->postJson('/api/v1/zenith/workouts', ['routine_id' => $routine->id])->assertUnprocessable()->assertJsonValidationErrors('routine_id');
    expect(Workout::query()->count())->toBe(0);
    config(['zenith.max_exercises_per_workout' => 50, 'zenith.max_sets_per_exercise' => 1]);
    $this->postJson('/api/v1/zenith/workouts', ['routine_id' => $routine->id])->assertUnprocessable()->assertJsonValidationErrors('routine_id');
    expect(Workout::query()->count())->toBe(0);
    config(['zenith.max_sets_per_exercise' => 30, 'zenith.max_drops_per_set' => 1]);
    $this->postJson('/api/v1/zenith/workouts', ['routine_id' => $routine->id])->assertUnprocessable()->assertJsonValidationErrors('routine_id');
    expect(Workout::query()->count())->toBe(0);
});

it('deletes the replaced workouts atomically when logging a merge', function () {
    $user = zenithUser();
    $first = fixtureWorkout($user);
    $second = fixtureWorkout($user);
    loginZenith($this, $user);
    $body = workoutDocument() + ['replaces' => [strtoupper($first->id), $second->id]];
    $created = $this->postJson('/api/v1/zenith/workouts/log', $body)->assertCreated()->json('data.id');
    expect(Workout::query()->whereKey([$first->id, $second->id])->count())->toBe(0)
        ->and(Workout::query()->whereKey($created)->exists())->toBeTrue();
});

it('saves nothing when a replaced workout is missing', function () {
    $user = zenithUser();
    $kept = fixtureWorkout($user);
    loginZenith($this, $user);
    $body = workoutDocument() + ['replaces' => [$kept->id, (string) Str::uuid7()]];
    $this->postJson('/api/v1/zenith/workouts/log', $body)->assertNotFound();
    expect(Workout::query()->where('user_id', $user->id)->pluck('id')->all())->toBe([$kept->id]);
});
