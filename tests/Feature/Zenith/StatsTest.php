<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Platform\Accounts\Models\UserPreference;
use Zenith\Exercises\Models\Exercise;

require_once __DIR__.'/WorkoutFixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-13T12:00:00Z'));
});

it('summarizes completed sessions by snapshot muscle and Monday weeks across a year boundary', function () {
    $user = zenithUser();
    $exercise = customZenithExercise($user);
    $first = [...workoutDocument($exercise->id), 'started_at' => '2025-12-31T10:00:00Z', 'completed_at' => '2025-12-31T11:00:00Z'];
    fixtureWorkout($user, $first);
    fixtureWorkout($user, [...$first, 'started_at' => '2026-01-01T10:00:00Z', 'completed_at' => '2026-01-01T11:00:00Z']);
    fixtureWorkout($user, [...$first, 'started_at' => '2026-01-05T10:00:00Z', 'completed_at' => '2026-01-05T11:00:00Z']);
    $exercise->muscle_code = 'legs';
    $exercise->save();
    loginZenith($this, $user);
    $this->postJson('/api/v1/zenith/workouts/cardio', ['activity_type' => 'running', 'started_at' => '2026-01-01T12:00:00Z', 'duration_seconds' => 1800, 'distance_meters' => 5000])->assertCreated();
    $current = $this->postJson('/api/v1/zenith/workouts')->assertCreated()->json('data.id');
    $this->postJson('/api/v1/zenith/workouts/'.$current.'/cancel')->assertOk();
    $this->getJson('/api/v1/zenith/stats/summary?from=2025-12-31&to=2026-01-05')->assertOk()->assertExactJson(['data' => [
        'workouts_count' => 4, 'strength_count' => 3, 'cardio_count' => 1, 'training_days_count' => 3,
        'total_volume_kg' => 2550, 'completed_sets_count' => 6, 'effective_sets_count' => 3,
        'total_duration_seconds' => 12600, 'cardio_distance_meters' => 5000,
        'by_muscle' => [['muscle_code' => 'chest', 'effective_sets_count' => 3, 'volume_kg' => 2550]],
        'by_week' => [
            ['week_start' => '2025-12-29', 'workouts_count' => 3, 'training_days_count' => 2, 'total_volume_kg' => 1700],
            ['week_start' => '2026-01-05', 'workouts_count' => 1, 'training_days_count' => 1, 'total_volume_kg' => 850],
        ],
    ]]);
});

it('uses the last 28 inclusive local dates and accepts at most 366 days', function () {
    $user = zenithUser();
    UserPreference::query()->create(['user_id' => $user->id, 'timezone' => 'Pacific/Auckland', 'locale' => 'es-ES', 'theme' => 'system']);
    fixtureWorkout($user, [...workoutDocument(), 'started_at' => '2026-09-16T12:00:00Z', 'completed_at' => '2026-09-16T13:00:00Z']);
    fixtureWorkout($user, [...workoutDocument(), 'started_at' => '2026-09-15T10:00:00Z', 'completed_at' => '2026-09-15T11:00:00Z']);
    loginZenith($this, $user);
    // It is October 14 in Auckland, so the lower inclusive day is September 17.
    $this->getJson('/api/v1/zenith/stats/summary')->assertOk()->assertJsonPath('data.workouts_count', 1);
    $this->getJson('/api/v1/zenith/stats/summary?from=2025-01-01&to=2026-01-01')->assertOk();
    $this->getJson('/api/v1/zenith/stats/summary?from=2025-01-01&to=2026-01-02')->assertUnprocessable()->assertJsonValidationErrors('to');
    $this->getJson('/api/v1/zenith/stats/summary?from=2026-02-01&to=2026-01-01')->assertUnprocessable()->assertJsonValidationErrors('to');
});

it('returns paginated exercise history, combined repeated slots, drops and the last session', function () {
    $user = zenithUser();
    $exercise = customZenithExercise($user);
    $older = fixtureWorkout($user, [...workoutDocument($exercise->id), 'started_at' => '2026-10-01T10:00:00Z', 'completed_at' => '2026-10-01T11:00:00Z']);
    $document = workoutDocument($exercise->id);
    $document['exercises'][] = $document['exercises'][0];
    $recent = fixtureWorkout($user, $document);
    $neverTrained = Exercise::query()->where('system_key', 'squat')->sole();
    loginZenith($this, $user);
    $this->getJson('/api/v1/zenith/exercises/'.$neverTrained->id.'/last')->assertExactJson(['data' => null]);
    $this->getJson('/api/v1/zenith/exercises/'.$neverTrained->id.'/history')->assertOk()->assertJsonCount(0, 'data');
    $latest = $this->getJson('/api/v1/zenith/exercises/'.$exercise->id.'/history?per_page=1')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.workout_id', $recent->id)->assertJsonPath('data.0.volume_kg', 1700)
        ->assertJsonPath('data.0.best_set.estimated_1rm_kg', 56.25)->assertJsonCount(4, 'data.0.sets')->assertJsonCount(2, 'data.0.sets.1.drops')->json('data.0');
    $this->getJson('/api/v1/zenith/exercises/'.$exercise->id.'/history?per_page=1&page=2')->assertJsonPath('data.0.workout_id', $older->id);
    $this->getJson('/api/v1/zenith/exercises/'.$exercise->id.'/last')->assertExactJson(['data' => $latest]);
    $this->patchJson('/api/v1/zenith/exercises/'.$exercise->id, ['is_active' => false])->assertOk();
    $this->getJson('/api/v1/zenith/exercises/'.$exercise->id.'/last')->assertJsonPath('data.workout_id', $recent->id);
});

it('lists only completed history with inclusive filters, aggregates and no full documents', function () {
    $user = zenithUser();
    $routine = fixtureZenithRoutine($user);
    $first = fixtureWorkout($user, [...workoutDocument(), 'routine_id' => $routine->id]);
    $squat = Exercise::query()->where('system_key', 'squat')->sole();
    fixtureWorkout($user, [...workoutDocument($squat->id), 'started_at' => '2026-10-11T10:00:00Z', 'completed_at' => '2026-10-11T11:00:00Z']);
    loginZenith($this, $user);
    $this->postJson('/api/v1/zenith/workouts')->assertCreated();
    $this->getJson('/api/v1/zenith/workouts?per_page=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.id', $first->id)->assertJsonPath('data.0.total_volume_kg', 850)->assertJsonPath('data.0.completed_sets_count', 2)
        ->assertJsonPath('data.0.exercises_count', 1)->assertJsonMissingPath('data.0.exercises')->assertJsonMissingPath('data.0.notes');
    $this->getJson('/api/v1/zenith/workouts?from=2026-10-12&to=2026-10-12&routine_id='.$routine->id)->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/zenith/workouts?exercise_id='.$squat->id)->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/zenith/workouts?session_type=cardio')->assertJsonCount(0, 'data');
});

it('keeps query counts bounded for lists, details and paginated histories', function () {
    $user = zenithUser();
    $small = fixtureWorkout($user);
    $body = workoutDocument();
    $body['exercises'] = array_fill(0, 10, $body['exercises'][0]);
    $large = fixtureWorkout($user, $body);
    loginZenith($this, $user);
    $exerciseId = $small->exercises[0]->exercise_id;
    $paths = [
        ['/api/v1/zenith/workouts?per_page=1', '/api/v1/zenith/workouts?per_page=20', 4],
        ['/api/v1/zenith/workouts/'.$small->id, '/api/v1/zenith/workouts/'.$large->id, 4],
        ['/api/v1/zenith/exercises/'.$exerciseId.'/history?per_page=1', '/api/v1/zenith/exercises/'.$exerciseId.'/history?per_page=50', 6],
    ];
    DB::enableQueryLog();
    try {
        foreach ($paths as [$smallPath, $largePath, $maximum]) {
            $counts = [];
            foreach ([$smallPath, $largePath] as $path) {
                DB::flushQueryLog();
                $this->getJson($path)->assertOk();
                $counts[] = count(array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'zenith_')));
            }
            expect($counts[0])->toBe($counts[1])->and($counts[1])->toBeLessThanOrEqual($maximum);
        }
    } finally {
        DB::disableQueryLog();
    }
});

it('filters personal bests by muscle and orders them by exercise name', function () {
    $user = zenithUser();
    $z = customZenithExercise($user, ['name' => 'Z prueba', 'muscle_code' => 'legs']);
    $a = customZenithExercise($user, ['name' => 'A prueba']);
    fixtureWorkout($user, workoutDocument($z->id));
    fixtureWorkout($user, workoutDocument($a->id));
    loginZenith($this, $user);
    $this->getJson('/api/v1/zenith/personal-bests')->assertJsonCount(2, 'data')->assertJsonPath('data.0.exercise.id', $a->id);
    $this->getJson('/api/v1/zenith/personal-bests?muscle=legs')->assertJsonCount(1, 'data')->assertJsonPath('data.0.exercise.id', $z->id);
    $route = Route::getRoutes()->match(Request::create('/api/v1/zenith/personal-bests/rebuild', 'POST'));
    expect($route->gatherMiddleware())->toContain('throttle:sensitive');
});

it('validates list, history and summary filters', function (string $path, string $field) {
    loginZenith($this, zenithUser());
    $exercise = Exercise::query()->where('system_key', 'bench-press')->sole();
    $this->getJson('/api/v1/zenith/'.str_replace('{exercise}', $exercise->id, $path))->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    ['workouts?per_page=0', 'per_page'], ['workouts?per_page=101', 'per_page'], ['workouts?page=0', 'page'],
    ['workouts?from=2026-10-12&to=2026-10-11', 'to'], ['workouts?session_type=other', 'session_type'],
    ['exercises/{exercise}/history?per_page=51', 'per_page'], ['exercises/{exercise}/history?per_page=0', 'per_page'],
    ['personal-bests?muscle=unknown', 'muscle'], ['stats/summary?from=not-a-date', 'from'],
]);
