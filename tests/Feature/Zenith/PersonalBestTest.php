<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Zenith\PersonalBests\Actions\EstimatedOneRepMax;
use Zenith\PersonalBests\Models\PersonalBestProjection;
use Zenith\Workouts\Actions\CompleteWorkout;
use Zenith\Workouts\Actions\ReplaceWorkout;
use Zenith\Workouts\Actions\StartWorkout;

require_once __DIR__.'/WorkoutFixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-13T12:00:00Z'));
});

it('calculates the canonical one rep maximum with half up rounding', function (float $weight, int $reps, float $expected) {
    expect(EstimatedOneRepMax::calculate($weight, $reps))->toBe($expected);
})->with([
    [100.0, 1, 100.0], [100.0, 5, 112.5], [100.0, 30, 514.29], [100.0, 40, 514.29],
    [12.25, 5, 13.78], [0.04, 5, 0.05], [20.55, 8, 25.51], [0.0, 5, 0.0], [10.0, 0, 0.0],
]);

it('reports first marks, weight improvements, one rep max only improvements and no improvement', function () {
    $user = zenithUser();
    loginZenith($this, $user);
    $cases = [
        [50, 1, ['max_weight', 'estimated_1rm'], [null, null]],
        [60, 1, ['max_weight', 'estimated_1rm'], [50, 50]],
        [50, 10, ['estimated_1rm'], [60]],
        [40, 5, [], []],
    ];
    foreach ($cases as [$weight, $reps, $expectedKinds, $previous]) {
        $resource = $this->postJson('/api/v1/zenith/workouts', ['started_at' => '2026-10-13T10:00:00Z'])->assertCreated()->json('data');
        $body = workoutDocument(null, [['set_type' => 'R', 'set_kind' => 'normal', 'weight_kg' => $weight, 'reps' => $reps]]);
        $body['started_at'] = $resource['started_at'];
        $body['version'] = 1;
        $this->putJson('/api/v1/zenith/workouts/'.$resource['id'], $body)->assertOk();
        $marks = $this->postJson('/api/v1/zenith/workouts/'.$resource['id'].'/complete', ['version' => 2])->assertOk()->json('meta.personal_bests');
        expect(array_column($marks, 'kind'))->toBe($expectedKinds)->and(array_column($marks, 'previous_value_kg'))->toEqual($previous);
    }
});

it('excludes warmups, drops, drafts and cancelled workouts from records', function () {
    $user = zenithUser();
    $workout = fixtureWorkout($user, workoutDocument(null, [
        ['set_type' => 'W', 'set_kind' => 'normal', 'weight_kg' => 200, 'reps' => 20],
        ['set_type' => 'R', 'set_kind' => 'dropset', 'weight_kg' => 50, 'reps' => 1, 'drops' => [['weight_kg' => 300, 'reps' => 30]]],
    ]));
    loginZenith($this, $user);
    $resource = $this->postJson('/api/v1/zenith/workouts')->assertCreated()->json('data');
    $body = workoutDocument(null, [['set_type' => 'F', 'set_kind' => 'normal', 'weight_kg' => 400, 'reps' => 30]]);
    $this->putJson('/api/v1/zenith/workouts/'.$resource['id'], [...$body, 'started_at' => $resource['started_at'], 'version' => 1])->assertOk();
    $this->getJson('/api/v1/zenith/personal-bests')->assertOk()->assertJsonPath('data.0.max_weight_kg', 50)->assertJsonPath('data.0.max_estimated_1rm_kg', 50);
    $this->postJson('/api/v1/zenith/workouts/'.$resource['id'].'/cancel')->assertOk();
    $this->postJson('/api/v1/zenith/personal-bests/rebuild')->assertOk()->assertJsonPath('data.0.max_weight_kg', 50);
    $this->deleteJson('/api/v1/zenith/workouts/'.$workout->id)->assertNoContent();
    $this->getJson('/api/v1/zenith/personal-bests')->assertJsonCount(0, 'data');
});

it('recalculates downward when old sessions are edited or deleted and removes empty projections', function () {
    $user = zenithUser();
    $old = fixtureWorkout($user, [...workoutDocument(null, [['set_type' => 'R', 'set_kind' => 'normal', 'weight_kg' => 100, 'reps' => 5]]), 'started_at' => '2026-10-01T10:00:00Z', 'completed_at' => '2026-10-01T11:00:00Z']);
    $recent = fixtureWorkout($user, workoutDocument(null, [['set_type' => 'R', 'set_kind' => 'normal', 'weight_kg' => 80, 'reps' => 5]]));
    loginZenith($this, $user);
    $this->getJson('/api/v1/zenith/personal-bests')->assertJsonPath('data.0.max_weight_kg', 100);
    $body = workoutReplacement($old->payload());
    $body['exercises'][0]['sets'][0]['weight_kg'] = 60;
    $this->putJson('/api/v1/zenith/workouts/'.$old->id, $body)->assertOk();
    $this->getJson('/api/v1/zenith/personal-bests')->assertJsonPath('data.0.max_weight_kg', 80)->assertJsonPath('data.0.max_estimated_1rm_kg', 90);
    $this->deleteJson('/api/v1/zenith/workouts/'.$recent->id)->assertNoContent();
    $this->getJson('/api/v1/zenith/personal-bests')->assertJsonPath('data.0.max_weight_kg', 60);
    $this->deleteJson('/api/v1/zenith/workouts/'.$old->id)->assertNoContent();
    $this->getJson('/api/v1/zenith/personal-bests')->assertJsonCount(0, 'data');
});

it('breaks ties by weight repetitions then earliest workout completion and set id', function () {
    $user = zenithUser();
    $newer = fixtureWorkout($user, workoutDocument(null, [['set_type' => 'R', 'set_kind' => 'normal', 'weight_kg' => 50, 'reps' => 5]]));
    $older = fixtureWorkout($user, [...workoutDocument(null, [
        ['set_type' => 'R', 'set_kind' => 'normal', 'weight_kg' => 50, 'reps' => 5],
        ['set_type' => 'R', 'set_kind' => 'normal', 'weight_kg' => 50, 'reps' => 5],
    ]), 'started_at' => '2026-10-01T10:00:00Z', 'completed_at' => '2026-10-01T11:00:00Z']);
    $winner = $older->exercises[0]->mainSets()->sortBy('id')->first();
    $projection = PersonalBestProjection::query()->sole();
    expect($projection->max_weight_set_id)->toBe($winner->id)->and($projection->max_estimated_1rm_set_id)->toBe($winner->id);
    loginZenith($this, $user);
    $body = workoutReplacement($newer->payload());
    $body['exercises'][0]['sets'][0]['reps'] = 6;
    $this->putJson('/api/v1/zenith/workouts/'.$newer->id, $body)->assertOk();
    expect($projection->fresh()->max_weight_set_id)->toBe($newer->exercises[0]->mainSets()[0]->id);
});

it('rebuilds the same projection incrementally and from scratch and is idempotent', function () {
    $user = zenithUser();
    fixtureWorkout($user);
    fixtureWorkout($user, [...workoutDocument(null, [['set_type' => 'F', 'set_kind' => 'normal', 'weight_kg' => 70.25, 'reps' => 12]]), 'started_at' => '2026-10-11T10:00:00Z', 'completed_at' => '2026-10-11T11:00:00Z']);
    loginZenith($this, $user);
    $before = $this->getJson('/api/v1/zenith/personal-bests')->assertOk()->json('data');
    $attributes = PersonalBestProjection::query()->sole()->fresh()->getAttributes();
    $this->postJson('/api/v1/zenith/personal-bests/rebuild')->assertOk()->assertExactJson(['data' => $before]);
    expect(PersonalBestProjection::query()->sole()->getAttributes())->toEqual($attributes);
    PersonalBestProjection::query()->where('user_id', $user->id)->delete();
    $rebuilt = $this->postJson('/api/v1/zenith/personal-bests/rebuild')->assertOk()->json('data');
    expect($rebuilt)->toEqual($before);
    $this->postJson('/api/v1/zenith/personal-bests/rebuild')->assertOk()->assertExactJson(['data' => $rebuilt]);
});

it('rolls back both completion and its projection when auditing fails', function () {
    $user = zenithUser();
    $workout = app(StartWorkout::class)->execute($user, ['started_at' => '2026-10-13T10:00:00Z']);
    app(ReplaceWorkout::class)->execute($user, $workout->id, [...workoutDocument(), 'version' => 1, 'started_at' => $workout->started_at->toISOString()]);
    // A database constraint failure is used instead of a partial facade mock.
    DB::statement("ALTER TABLE audit_entries ADD CONSTRAINT reject_workout_test_audit CHECK (action <> 'zenith.workout.completed')");
    try {
        app(CompleteWorkout::class)->execute($user, $workout->id, ['version' => 2]);
        $this->fail('La auditoría debía rechazar la transacción.');
    } catch (QueryException) {
        expect($workout->fresh()->status)->toBe('in_progress')->and(PersonalBestProjection::query()->count())->toBe(0);
    } finally {
        DB::statement('ALTER TABLE audit_entries DROP CONSTRAINT reject_workout_test_audit');
    }
});
