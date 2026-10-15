<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Identity\Enums\UserRole;
use Zenith\Exercises\Models\Exercise;
use Zenith\Workouts\Actions\StartWorkout;
use Zenith\Workouts\Models\Workout;

require_once __DIR__.'/WorkoutFixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-13T12:00:00Z'));
});

dataset('zenith workout endpoints', [
    ['GET', 'workouts'], ['POST', 'workouts'], ['GET', 'workouts/current'],
    ['POST', 'workouts/log'], ['POST', 'workouts/cardio'],
    ['GET', 'workouts/019a0000-0000-7000-8000-000000000001'],
    ['PUT', 'workouts/019a0000-0000-7000-8000-000000000001'],
    ['DELETE', 'workouts/019a0000-0000-7000-8000-000000000001'],
    ['POST', 'workouts/019a0000-0000-7000-8000-000000000001/complete'],
    ['POST', 'workouts/019a0000-0000-7000-8000-000000000001/cancel'],
    ['PUT', 'workouts/019a0000-0000-7000-8000-000000000001/cardio'],
    ['GET', 'exercises/019a0000-0000-7000-8000-000000000001/history'],
    ['GET', 'exercises/019a0000-0000-7000-8000-000000000001/last'],
    ['GET', 'personal-bests'], ['POST', 'personal-bests/rebuild'], ['GET', 'stats/summary'],
]);

it('requires a session on every workout and statistics route', function (string $method, string $path) {
    $this->json($method, '/api/v1/zenith/'.$path)->assertUnauthorized();
})->with('zenith workout endpoints');

it('requires Zenith access including for administrators on all new routes', function (string $method, string $path, UserRole $role) {
    loginZenith($this, userWithoutZenith(['role' => $role]));
    $this->json($method, '/api/v1/zenith/'.$path)->assertForbidden();
})->with('zenith workout endpoints')->with([UserRole::USER, UserRole::ADMIN]);

it('makes foreign and missing workouts identical before validating their bodies', function (string $method, string $suffix, UserRole $role) {
    $user = zenithUser(['role' => $role]);
    $foreign = fixtureWorkout(zenithUser());
    $before = $foreign->fresh()->getAttributes();
    loginZenith($this, $user);
    $missing = $this->json($method, '/api/v1/zenith/workouts/'.Str::uuid7().$suffix)->assertNotFound()->json();
    $other = $this->json($method, '/api/v1/zenith/workouts/'.$foreign->id.$suffix)->assertNotFound()->json();
    expect($other)->toEqual($missing)->and($foreign->fresh()->getAttributes())->toEqual($before);
})->with([['GET', ''], ['PUT', ''], ['DELETE', ''], ['POST', '/complete'], ['POST', '/cancel'], ['PUT', '/cardio']])->with([UserRole::USER, UserRole::ADMIN]);

it('isolates current session, history, projections, summary and rebuild from other accounts', function (UserRole $role) {
    $foreignUser = zenithUser();
    $foreign = customZenithExercise($foreignUser);
    fixtureWorkout($foreignUser, workoutDocument($foreign->id));
    fixtureWorkout($foreignUser);
    app(StartWorkout::class)->execute($foreignUser, []);
    $before = DB::table('zenith_personal_best_projections')->where('user_id', $foreignUser->id)->orderBy('id')->get()->all();
    $user = zenithUser(['role' => $role]);
    loginZenith($this, $user);
    $this->getJson('/api/v1/zenith/workouts')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/zenith/workouts/current')->assertExactJson(['data' => null]);
    $this->getJson('/api/v1/zenith/personal-bests')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/zenith/stats/summary')->assertOk()->assertJsonPath('data.workouts_count', 0)->assertJsonPath('data.total_volume_kg', 0);
    $system = Exercise::query()->where('system_key', 'bench-press')->sole();
    $this->getJson('/api/v1/zenith/exercises/'.$system->id.'/history')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/zenith/exercises/'.$system->id.'/last')->assertExactJson(['data' => null]);
    $this->postJson('/api/v1/zenith/personal-bests/rebuild', ['user_id' => $foreignUser->id])->assertOk()->assertJsonCount(0, 'data');
    expect(DB::table('zenith_personal_best_projections')->where('user_id', $foreignUser->id)->orderBy('id')->get()->all())->toEqual($before);
    foreach (['history', 'last'] as $suffix) {
        $missing = $this->getJson('/api/v1/zenith/exercises/'.Str::uuid7().'/'.$suffix)->assertNotFound()->json();
        expect($this->getJson('/api/v1/zenith/exercises/'.$foreign->id.'/'.$suffix)->assertNotFound()->json())->toEqual($missing);
    }
    $this->postJson('/api/v1/zenith/workouts')->assertCreated();
    expect(Workout::query()->where('user_id', $user->id)->count())->toBe(1);
})->with([UserRole::USER, UserRole::ADMIN]);

it('returns field errors for unavailable routines, catalog exercises and child ids', function () {
    $user = zenithUser();
    $foreignExercise = customZenithExercise(zenithUser());
    $foreignRoutine = fixtureZenithRoutine(zenithUser());
    $own = fixtureWorkout($user);
    $foreignWorkout = fixtureWorkout(zenithUser());
    loginZenith($this, $user);
    foreach ([$foreignRoutine->id, (string) Str::uuid7()] as $id) {
        $this->postJson('/api/v1/zenith/workouts', ['routine_id' => $id])->assertUnprocessable()->assertJsonValidationErrors('routine_id');
        $this->postJson('/api/v1/zenith/workouts/log', [...workoutDocument(), 'routine_id' => $id])->assertUnprocessable()->assertJsonValidationErrors('routine_id');
    }
    foreach ([$foreignExercise->id, (string) Str::uuid7()] as $id) {
        $this->postJson('/api/v1/zenith/workouts/log', workoutDocument($id))->assertUnprocessable()->assertJsonValidationErrors('exercises.0.exercise_id');
        $body = workoutReplacement($own->payload());
        $body['exercises'][0]['exercise_id'] = $id;
        $this->putJson('/api/v1/zenith/workouts/'.$own->id, $body)->assertUnprocessable()->assertJsonValidationErrors('exercises.0.exercise_id');
    }
    $body = workoutReplacement($own->payload());
    $body['exercises'][0]['id'] = $foreignWorkout->exercises[0]->id;
    $this->putJson('/api/v1/zenith/workouts/'.$own->id, $body)->assertUnprocessable()->assertJsonValidationErrors('exercises.0.id');
    $body = workoutReplacement($own->payload());
    $body['exercises'][0]['sets'][0]['id'] = $foreignWorkout->exercises[0]->mainSets()[0]->id;
    $this->putJson('/api/v1/zenith/workouts/'.$own->id, $body)->assertUnprocessable()->assertJsonValidationErrors('exercises.0.sets.0.id');
    $body = workoutReplacement($own->payload());
    $body['exercises'][0]['sets'][1]['drops'][0]['id'] = $foreignWorkout->exercises[0]->allSets->whereNotNull('parent_set_id')->first()->id;
    $this->putJson('/api/v1/zenith/workouts/'.$own->id, $body)->assertUnprocessable()->assertJsonValidationErrors('exercises.0.sets.1.drops.0.id');
});

it('treats malformed resource identifiers as missing', function (string $path) {
    loginZenith($this, zenithUser());
    $this->getJson('/api/v1/zenith/'.$path)->assertNotFound();
})->with(['workouts/not-a-uuid', 'exercises/not-a-uuid/history', 'exercises/not-a-uuid/last']);
