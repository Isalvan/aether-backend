<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Zenith\Exercises\Models\Exercise;
use Zenith\Planning\Models\TrainingSchedule;
use Zenith\Routines\Models\Routine;
use Zenith\Workouts\Models\Workout;

require_once __DIR__.'/Fixtures.php';
require_once __DIR__.'/WorkoutFixtures.php';

uses(RefreshDatabase::class);

it('creates a routine with the id the app generated and returns it again on retry', function () {
    loginZenith($this, zenithUser());
    $id = (string) Str::uuid7();
    $first = $this->postJson('/api/v1/zenith/routines', [...zenithDocument(), 'id' => strtoupper($id)])->assertCreated()->json('data');
    $again = $this->postJson('/api/v1/zenith/routines', [...zenithDocument(), 'id' => $id])->assertSuccessful()->json('data');

    expect($first['id'])->toBe($id)->and($again['id'])->toBe($id)->and(Routine::query()->count())->toBe(1);
});

it('logs strength and cardio workouts with the app id, once', function () {
    loginZenith($this, zenithUser());
    $id = (string) Str::uuid7();
    $body = [...workoutDocument(), 'id' => $id];
    $this->postJson('/api/v1/zenith/workouts/log', $body)->assertCreated()->assertJsonPath('data.id', $id);
    $this->postJson('/api/v1/zenith/workouts/log', $body)->assertOk()->assertJsonPath('data.id', $id);

    $cardio = (string) Str::uuid7();
    $body = ['id' => $cardio, 'activity_type' => 'treadmill', 'started_at' => '2026-10-12T14:00:00Z', 'duration_seconds' => 1800];
    $this->postJson('/api/v1/zenith/workouts/cardio', $body)->assertCreated()->assertJsonPath('data.id', $cardio);
    $this->postJson('/api/v1/zenith/workouts/cardio', $body)->assertOk()->assertJsonPath('data.id', $cardio);

    expect(Workout::query()->count())->toBe(2);
});

it('does not bring back a deleted workout by reusing its id', function () {
    loginZenith($this, zenithUser());
    $id = (string) Str::uuid7();
    $this->postJson('/api/v1/zenith/workouts/log', [...workoutDocument(), 'id' => $id])->assertCreated();
    $this->deleteJson('/api/v1/zenith/workouts/'.$id)->assertNoContent();

    $this->postJson('/api/v1/zenith/workouts/log', [...workoutDocument(), 'id' => $id])->assertConflict();
    expect(Workout::query()->count())->toBe(0);
});

it('creates templates and custom exercises with the app id', function () {
    loginZenith($this, zenithUser());
    $template = (string) Str::uuid7();
    $body = ['id' => $template, 'name' => 'Bloque', 'weeks_count' => 1, 'weeks' => [(object) []]];
    $this->postJson('/api/v1/zenith/plan-templates', $body)->assertCreated()->assertJsonPath('data.id', $template);
    $this->postJson('/api/v1/zenith/plan-templates', $body)->assertCreated()->assertJsonPath('data.id', $template);
    expect(TrainingSchedule::query()->where('kind', 'template')->count())->toBe(1);

    $exercise = (string) Str::uuid7();
    $body = ['id' => $exercise, 'name' => 'Remo en anillas', 'muscle_code' => 'back', 'equipment_code' => 'other'];
    $this->postJson('/api/v1/zenith/exercises', $body)->assertCreated()->assertJsonPath('data.id', $exercise);
    $this->postJson('/api/v1/zenith/exercises', $body)->assertCreated()->assertJsonPath('data.id', $exercise);
    expect(Exercise::query()->whereNotNull('owner_user_id')->count())->toBe(1);
});

it('refuses an id that belongs to another account', function () {
    $owner = zenithUser();
    loginZenith($this, $owner);
    $id = (string) Str::uuid7();
    $this->postJson('/api/v1/zenith/routines', [...zenithDocument(), 'id' => $id])->assertCreated();
    $this->postJson('/api/v1/zenith/exercises', ['id' => $exercise = (string) Str::uuid7(), 'name' => 'Propio', 'muscle_code' => 'arms', 'equipment_code' => 'other'])->assertCreated();

    loginZenith($this, zenithUser());
    $this->postJson('/api/v1/zenith/routines', [...zenithDocument(), 'id' => $id])->assertConflict();
    $this->postJson('/api/v1/zenith/exercises', ['id' => $exercise, 'name' => 'Otro', 'muscle_code' => 'arms', 'equipment_code' => 'other'])->assertConflict();
    $this->postJson('/api/v1/zenith/routines', [...zenithDocument(), 'id' => 'no-es-uuid'])->assertUnprocessable();
});

it('seeds the illustrated library with stable keys', function () {
    expect(Exercise::query()->whereNull('owner_user_id')->count())->toBe(35 + 384)
        ->and(Exercise::query()->where('system_key', 'bulgarian-split-squat')->value('muscle_code'))->toBe('legs')
        ->and(Exercise::query()->where('system_key', 'bench-press')->count())->toBe(1);
});

it('keeps favourites and saved report configurations in the settings', function () {
    loginZenith($this, zenithUser());
    $configs = [['id' => 'r1', 'name' => 'Mensual', 'sections' => ['workouts' => ['period' => 'month']]]];
    $this->putJson('/api/v1/zenith/settings', ['favorite_exercises' => ['bench-press', 'squat'], 'report_configs' => $configs])->assertOk()
        ->assertJsonPath('data.favorite_exercises', ['bench-press', 'squat'])
        ->assertJsonPath('data.report_configs.0.name', 'Mensual');
    $this->getJson('/api/v1/zenith/settings')->assertJsonPath('data.favorite_exercises.1', 'squat');
    $this->putJson('/api/v1/zenith/settings', ['favorite_exercises' => ['squat', 'squat']])->assertUnprocessable();
});
