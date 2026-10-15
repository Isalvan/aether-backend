<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Platform\Accounts\Models\UserPreference;
use Platform\Audit\Models\AuditEntry;
use Zenith\Exercises\Models\Exercise;
use Zenith\Workouts\Models\Workout;
use Zenith\Workouts\Models\WorkoutSet;

require_once __DIR__.'/WorkoutFixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-13T12:00:00Z'));
});

it('starts an empty session with settings, server identity and a single current session', function () {
    $user = zenithUser();
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/settings', ['effort_scale' => 'rir'])->assertOk();
    $this->getJson('/api/v1/zenith/workouts/current')->assertExactJson(['data' => null]);
    $fake = (string) Str::uuid7();
    $session = $this->postJson('/api/v1/zenith/workouts', ['id' => $fake, 'user_id' => $fake, 'version' => 99, 'status' => 'completed', 'local_date' => '1900-01-01', 'created_at' => '1900-01-01'])
        ->assertCreated()->assertJsonPath('data.name', 'Entrenamiento')->assertJsonPath('data.effort_scale', 'rir')->assertJsonPath('data.version', 1)->assertJsonPath('data.status', 'in_progress')->assertJsonPath('data.duration_seconds', null)->assertJsonCount(0, 'data.exercises')->json('data');
    expect($session['id'])->not->toBe($fake)->and(Workout::query()->findOrFail($session['id'])->user_id)->toBe($user->id);
    $this->getJson('/api/v1/zenith/workouts/current')->assertOk()->assertJsonPath('data.id', $session['id']);
    $this->postJson('/api/v1/zenith/workouts')->assertConflict()->assertJsonPath('data.workout_id', $session['id']);
    expect(Workout::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('preloads principal exercises, snapshots and all planned sets including empty descents', function () {
    $user = zenithUser();
    $routine = fixtureZenithRoutine($user);
    loginZenith($this, $user);
    $result = $this->postJson('/api/v1/zenith/workouts', ['routine_id' => $routine->id])->assertCreated()->assertJsonPath('data.name', $routine->name)->assertJsonPath('data.routine_id', $routine->id)->assertJsonCount(2, 'data.exercises')->json('data');
    foreach ($routine->slots as $ei => $slot) {
        $actual = $result['exercises'][$ei];
        $source = $slot->options[0]->exercise;
        expect($actual['routine_slot_id'])->toBe($slot->id)->and($actual['exercise_id'])->toBe($source->id)
            ->and($actual['name'])->toBe($source->name)->and($actual['muscle_code'])->toBe($source->muscle_code)
            ->and($actual['equipment_code'])->toBe($source->equipment_code);
        foreach ($slot->sets as $si => $planned) {
            $set = $actual['sets'][$si];
            expect($set['routine_set_id'])->toBe($planned->id)->and($set['set_type'])->toBe($planned->getAttribute('set_type'))
                ->and($set['set_kind'])->toBe($planned->getAttribute('set_kind'))->and($set['target_rpe'])->toEqual($planned->getAttribute('target_rpe'))
                ->and($set['weight_kg'])->toEqual($planned->getAttribute('target_weight_kg'))->and($set['reps'])->toBeNull()
                ->and($set['completed_at'])->toBeNull()->and($set['drops'])->toHaveCount($planned->getAttribute('planned_drops'));
            foreach ($set['drops'] as $di => $drop) {
                expect($drop['position'])->toBe($di)->and($drop['weight_kg'])->toBeNull()->and($drop['reps'])->toBeNull();
            }
        }
    }
});

it('saves a complete document retaining ids while reordering, deleting and creating', function () {
    $user = zenithUser();
    $routine = fixtureZenithRoutine($user);
    loginZenith($this, $user);
    $resource = $this->postJson('/api/v1/zenith/workouts', ['routine_id' => $routine->id])->assertCreated()->json('data');
    $body = workoutReplacement($resource);
    $first = $body['exercises'][0];
    $second = $body['exercises'][1];
    $removedSet = $first['sets'][0]['id'];
    $first['sets'] = [$first['sets'][1], ['set_type' => 'R', 'set_kind' => 'normal', 'weight_kg' => 25, 'reps' => 8]];
    $first['sets'][0]['drops'] = array_reverse($first['sets'][0]['drops']);
    $first['sets'][0]['drops'][] = ['weight_kg' => 10, 'reps' => 6];
    $first['sets'][0]['reps'] = 5;
    $body['exercises'] = [$second, $first, ['exercise_id' => $first['exercise_id'], 'sets' => []]];
    $result = $this->putJson('/api/v1/zenith/workouts/'.$resource['id'], $body)->assertOk()->assertJsonPath('data.version', 2)->json('data');
    expect($result['exercises'][0]['id'])->toBe($second['id'])->and($result['exercises'][1]['id'])->toBe($first['id'])
        ->and($result['exercises'][1]['position'])->toBe(1)->and($result['exercises'][1]['sets'][0]['id'])->toBe($first['sets'][0]['id'])
        ->and($result['exercises'][1]['sets'][0]['routine_set_id'])->toBe($first['sets'][0]['routine_set_id'])
        ->and($result['exercises'][1]['sets'][0]['drops'][0]['id'])->toBe($first['sets'][0]['drops'][0]['id']);
    expect(WorkoutSet::query()->find($removedSet))->toBeNull();
    $body = workoutReplacement($result);
    $removedExercise = $result['exercises'][0]['id'];
    array_shift($body['exercises']);
    $this->putJson('/api/v1/zenith/workouts/'.$resource['id'], $body)->assertOk()->assertJsonCount(2, 'data.exercises')->assertJsonPath('data.exercises.0.position', 0);
    $this->assertDatabaseMissing('zenith_workout_exercises', ['id' => $removedExercise]);
});

it('rejects stale versions without changing any stored rows', function (string $operation) {
    $user = zenithUser();
    $routine = fixtureZenithRoutine($user);
    loginZenith($this, $user);
    $resource = $this->postJson('/api/v1/zenith/workouts', ['routine_id' => $routine->id])->assertCreated()->json('data');
    $before = Workout::query()->findOrFail($resource['id'])->fresh()->getAttributes();
    $setsBefore = WorkoutSet::query()->orderBy('id')->get()->map->getAttributes()->all();
    if ($operation === 'replace') {
        $this->putJson('/api/v1/zenith/workouts/'.$resource['id'], [...workoutReplacement($resource), 'version' => 2, 'name' => 'No guardar'])->assertConflict()->assertJsonPath('data.current_version', 1);
    } else {
        $this->postJson('/api/v1/zenith/workouts/'.$resource['id'].'/complete', ['version' => 2])->assertConflict()->assertJsonPath('data.current_version', 1);
    }
    expect(Workout::query()->findOrFail($resource['id'])->getAttributes())->toEqual($before)
        ->and(WorkoutSet::query()->orderBy('id')->get()->map->getAttributes()->all())->toEqual($setsBefore);
})->with(['replace', 'complete']);

it('sets, respects, preserves and removes series completion timestamps', function () {
    loginZenith($this, zenithUser());
    $resource = $this->postJson('/api/v1/zenith/workouts')->assertCreated()->json('data');
    $body = [...workoutDocument(), 'version' => 1, 'started_at' => $resource['started_at']];
    $body['exercises'][0]['sets'][1]['completed_at'] = '2026-10-13T11:55:00.000000Z';
    $saved = $this->putJson('/api/v1/zenith/workouts/'.$resource['id'], $body)->assertOk()->json('data');
    expect($saved['exercises'][0]['sets'][0]['completed_at'])->toBe('2026-10-13T12:00:00.000000Z')
        ->and($saved['exercises'][0]['sets'][1]['completed_at'])->toBe('2026-10-13T11:55:00.000000Z')
        ->and($saved['exercises'][0]['sets'][2]['completed_at'])->toBeNull();
    $body = workoutReplacement($saved);
    unset($body['exercises'][0]['sets'][1]['completed_at']);
    $body['exercises'][0]['sets'][0]['reps'] = 0;
    $body['exercises'][0]['sets'][2]['reps'] = 1;
    $this->putJson('/api/v1/zenith/workouts/'.$resource['id'], $body)->assertOk()
        ->assertJsonPath('data.exercises.0.sets.0.completed_at', null)
        ->assertJsonPath('data.exercises.0.sets.1.completed_at', '2026-10-13T11:55:00.000000Z')
        ->assertJsonPath('data.exercises.0.sets.2.completed_at', '2026-10-13T12:00:00.000000Z');
});

it('completes after cleaning incomplete sets, empty drops and exercises and computes volume', function () {
    loginZenith($this, zenithUser());
    $resource = $this->postJson('/api/v1/zenith/workouts', ['started_at' => '2026-10-13T10:00:00Z'])->assertCreated()->json('data');
    $body = [...workoutDocument(), 'version' => 1, 'started_at' => $resource['started_at']];
    $body['exercises'][] = ['exercise_id' => $body['exercises'][0]['exercise_id'], 'sets' => [['set_type' => 'R', 'set_kind' => 'normal']]];
    $this->putJson('/api/v1/zenith/workouts/'.$resource['id'], $body)->assertOk();
    $this->postJson('/api/v1/zenith/workouts/'.$resource['id'].'/complete', ['version' => 2, 'completed_at' => '2026-10-13T11:00:00Z'])
        ->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.version', 3)
        ->assertJsonPath('data.duration_seconds', 3600)->assertJsonPath('data.total_volume_kg', 850)
        ->assertJsonPath('data.completed_sets_count', 2)->assertJsonCount(1, 'data.exercises')
        ->assertJsonCount(2, 'data.exercises.0.sets')->assertJsonCount(2, 'data.exercises.0.sets.1.drops');
    $this->getJson('/api/v1/zenith/workouts/current')->assertExactJson(['data' => null]);
    $this->postJson('/api/v1/zenith/workouts/'.$resource['id'].'/cancel')->assertConflict();
});

it('rejects empty completion and rolls cleanup back', function () {
    $user = zenithUser();
    $routine = fixtureZenithRoutine($user);
    loginZenith($this, $user);
    $resource = $this->postJson('/api/v1/zenith/workouts', ['routine_id' => $routine->id])->assertCreated()->json('data');
    $this->postJson('/api/v1/zenith/workouts/'.$resource['id'].'/complete', ['version' => 1])->assertUnprocessable()->assertJsonPath('message', 'No hay ninguna serie completada.');
    $this->getJson('/api/v1/zenith/workouts/'.$resource['id'])->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.status', 'in_progress')->assertJsonCount(2, 'data.exercises');
});

it('captures local dates at creation and on start changes without rewriting them on timezone changes', function (string $timezone, string $start, string $expected) {
    $user = zenithUser();
    UserPreference::query()->create(['user_id' => $user->id, 'timezone' => $timezone, 'locale' => 'es-ES', 'theme' => 'system']);
    loginZenith($this, $user);
    $body = [...workoutDocument(), 'started_at' => $start, 'completed_at' => $start];
    $resource = $this->postJson('/api/v1/zenith/workouts/log', $body)->assertCreated()->assertJsonPath('data.local_date', $expected)->json('data');
    UserPreference::query()->whereKey($user->id)->update(['timezone' => 'UTC']);
    $saved = $this->putJson('/api/v1/zenith/workouts/'.$resource['id'], workoutReplacement($resource))->assertOk()->assertJsonPath('data.local_date', $expected)->json('data');
    $replacement = workoutReplacement($saved);
    $replacement['started_at'] = CarbonImmutable::parse($start)->subHour()->toISOString();
    $this->putJson('/api/v1/zenith/workouts/'.$resource['id'], $replacement)->assertOk()->assertJsonPath('data.local_date', CarbonImmutable::parse($replacement['started_at'])->toDateString());
})->with([['Pacific/Auckland', '2026-10-12T11:30:00Z', '2026-10-13'], ['America/Los_Angeles', '2026-10-12T06:30:00Z', '2026-10-11']]);

it('preserves snapshots after catalogue renaming and archiving and forbids replacing the referenced exercise', function () {
    $user = zenithUser();
    $source = customZenithExercise($user);
    $workout = fixtureWorkout($user, workoutDocument($source->id));
    $resource = $workout->payload();
    loginZenith($this, $user);
    $this->patchJson('/api/v1/zenith/exercises/'.$source->id, ['name' => 'Nombre nuevo', 'muscle_code' => 'legs', 'equipment_code' => 'machine', 'is_active' => false])->assertOk();
    $saved = $this->putJson('/api/v1/zenith/workouts/'.$workout->id, workoutReplacement($resource))->assertOk()->assertJsonPath('data.exercises.0.name', $source->name)->assertJsonPath('data.exercises.0.muscle_code', 'chest')->assertJsonPath('data.exercises.0.equipment_code', 'barbell')->json('data');
    $body = workoutReplacement($saved);
    $body['exercises'][0]['exercise_id'] = Exercise::query()->where('system_key', 'squat')->sole()->id;
    $this->putJson('/api/v1/zenith/workouts/'.$workout->id, $body)->assertUnprocessable()->assertJsonValidationErrors('exercises.0.exercise_id');
    $this->postJson('/api/v1/zenith/workouts/log', workoutDocument($source->id))->assertUnprocessable()->assertJsonValidationErrors('exercises.0.exercise_id');
    // Preserve 8.1's soft-delete behavior while keeping already recorded snapshots usable.
    $this->deleteJson('/api/v1/zenith/exercises/'.$source->id)->assertNoContent();
    $this->putJson('/api/v1/zenith/workouts/'.$workout->id, workoutReplacement($saved))->assertOk()->assertJsonPath('data.exercises.0.name', $source->name);
    $this->getJson('/api/v1/zenith/exercises/'.$source->id.'/history')->assertOk()->assertJsonCount(1, 'data');
});

it('logs a past workout while retaining the current session and audits only minimal context', function () {
    $user = zenithUser();
    loginZenith($this, $user);
    $current = $this->postJson('/api/v1/zenith/workouts')->assertCreated()->json('data.id');
    $this->postJson('/api/v1/zenith/workouts/log', workoutDocument())->assertCreated()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.completed_sets_count', 2);
    $this->getJson('/api/v1/zenith/workouts/current')->assertJsonPath('data.id', $current);
    $this->deleteJson('/api/v1/zenith/workouts/'.$current)->assertConflict();
    $this->postJson('/api/v1/zenith/workouts/'.$current.'/cancel')->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.duration_seconds', null);
    $this->putJson('/api/v1/zenith/workouts/'.$current, ['name' => 'Cambio', 'version' => 2, 'exercises' => []])->assertConflict();
    $this->postJson('/api/v1/zenith/workouts/'.$current.'/complete', ['version' => 2])->assertConflict();
    $this->getJson('/api/v1/zenith/workouts')->assertJsonCount(1, 'data');
    $this->deleteJson('/api/v1/zenith/workouts/'.$current)->assertNoContent();
    $actions = AuditEntry::query()->where('action', 'like', 'zenith.workout.%')->get();
    expect($actions->pluck('action')->all())->toContain('zenith.workout.logged', 'zenith.workout.cancelled', 'zenith.workout.deleted');
    foreach ($actions as $audit) {
        expect($audit->metadata)->toBe([])->and($audit->actor_user_id)->toBe($user->id);
    }
});

it('rejects invalid set values and dropset combinations', function (array $changes, string $field) {
    loginZenith($this, zenithUser());
    $body = workoutDocument(null, [['set_type' => 'R', 'set_kind' => 'normal', 'weight_kg' => 20, 'reps' => 5, ...$changes]]);
    $this->postJson('/api/v1/zenith/workouts/log', $body)->assertUnprocessable()->assertJsonValidationErrors('exercises.0.sets.0.'.$field);
})->with([
    [['set_type' => 'X'], 'set_type'], [['set_kind' => 'unknown'], 'set_kind'],
    [['set_type' => 'W', 'set_kind' => 'dropset'], 'set_type'], [['drops' => [[]]], 'drops'],
    [['weight_kg' => -1], 'weight_kg'], [['weight_kg' => 10000], 'weight_kg'], [['weight_kg' => 1.001], 'weight_kg'], [['weight_kg' => '10'], 'weight_kg'],
    [['reps' => -1], 'reps'], [['reps' => 1001], 'reps'], [['reps' => 1.5], 'reps'], [['reps' => '5'], 'reps'],
    [['rpe' => 10.1], 'rpe'], [['rpe' => 1.25], 'rpe'], [['target_rpe' => -1], 'target_rpe'],
    [['set_kind' => 'dropset', 'drops' => [['weight_kg' => 2.001]]], 'drops.0.weight_kg'],
    [['completed_at' => '2026-10-12'], 'completed_at'],
]);

it('enforces configurable workout document limits', function (string $key, int $limit, string $field) {
    loginZenith($this, zenithUser());
    config(['zenith.'.$key => $limit]);
    $body = workoutDocument();
    if ($key === 'max_exercises_per_workout') {
        $body['exercises'][] = $body['exercises'][0];
    }
    $this->postJson('/api/v1/zenith/workouts/log', $body)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([['max_exercises_per_workout', 1, 'exercises'], ['max_sets_per_exercise', 1, 'exercises.0.sets'], ['max_drops_per_set', 1, 'exercises.0.sets.1.drops']]);

it('enforces start recency, future dates and maximum duration', function () {
    loginZenith($this, zenithUser());
    config(['zenith.max_workout_hours' => 2]);
    $this->postJson('/api/v1/zenith/workouts', ['started_at' => '2026-10-13T09:59:59Z'])->assertUnprocessable()->assertJsonValidationErrors('started_at');
    $this->postJson('/api/v1/zenith/workouts', ['started_at' => '2026-10-13T12:00:01Z'])->assertUnprocessable()->assertJsonValidationErrors('started_at');
    $this->postJson('/api/v1/zenith/workouts/log', [...workoutDocument(), 'completed_at' => '2026-10-12T12:00:01Z'])->assertUnprocessable()->assertJsonValidationErrors('completed_at');
    $this->postJson('/api/v1/zenith/workouts/log', [...workoutDocument(), 'completed_at' => '2026-10-12T09:59:59Z'])->assertUnprocessable()->assertJsonValidationErrors('completed_at');
    $this->postJson('/api/v1/zenith/workouts/log', [...workoutDocument(), 'completed_at' => '2026-10-14T10:00:00Z'])->assertUnprocessable()->assertJsonValidationErrors('completed_at');
});

it('validates corrected starts against the recorded finish without changing history', function () {
    $user = zenithUser();
    $workout = fixtureWorkout($user);
    loginZenith($this, $user);
    $body = workoutReplacement($workout->payload());
    foreach (['2026-10-12T11:00:01Z', '2026-10-11T10:00:00Z'] as $start) {
        $this->putJson('/api/v1/zenith/workouts/'.$workout->id, [...$body, 'started_at' => $start])->assertUnprocessable()->assertJsonValidationErrors('started_at');
    }
    expect($workout->fresh()->version)->toBe(1);
});
