<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Platform\Audit\Models\AuditEntry;
use Zenith\Achievements\Models\Achievement;
use Zenith\Exercises\Models\Exercise;
use Zenith\Workouts\Actions\DeleteWorkout;

require_once __DIR__.'/WorkoutFixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-13T12:00:00.123456Z'));
});

it('returns every configured achievement with zero progress without persisting levels', function () {
    loginZenith($this, zenithUser());
    $audits = AuditEntry::query()->count();
    $data = $this->getJson('/api/v1/zenith/achievements')->assertOk()->assertJsonCount(count(config('zenith.achievements')), 'data')->json('data');
    foreach ($data as $item) {
        $definition = config('zenith.achievements.'.$item['code']);
        expect($item['name'])->toBe($definition['name'])->and($item['metric'])->toBe($definition['metric'])
            ->and($item['tiers'])->toEqual($definition['tiers'])->and((float) $item['value'])->toBe(0.0)
            ->and($item['level'])->toBe(0)->and($item['next_tier'])->toBe($definition['tiers'][0])->and($item['unlocked'])->toBe([]);
    }
    expect(Achievement::query()->count())->toBe(0)->and(AuditEntry::query()->count())->toBe($audits);
});

it('derives sessions volume weight and completed main sets with the rules of delivery 8.2', function () {
    $user = zenithUser();
    fixtureWorkout($user, workoutDocument(null, [
        ['set_type' => 'W', 'set_kind' => 'normal', 'weight_kg' => 1000, 'reps' => 1],
        ['set_type' => 'R', 'set_kind' => 'dropset', 'weight_kg' => 80, 'reps' => 1, 'drops' => [['weight_kg' => 2000, 'reps' => 2]]],
        ['set_type' => 'R', 'set_kind' => 'normal', 'weight_kg' => null, 'reps' => 10],
        ['set_type' => 'R', 'set_kind' => 'normal', 'weight_kg' => 999, 'reps' => null],
    ]));
    loginZenith($this, $user);
    $this->postJson('/api/v1/zenith/workouts/cardio', ['activity_type' => 'running', 'started_at' => '2026-10-12T14:00:00Z', 'duration_seconds' => 1800])->assertCreated();
    $id = $this->postJson('/api/v1/zenith/workouts')->assertCreated()->json('data.id');
    $this->postJson('/api/v1/zenith/workouts/'.$id.'/cancel')->assertOk();
    $this->postJson('/api/v1/zenith/workouts')->assertCreated();
    $data = collect($this->getJson('/api/v1/zenith/achievements')->assertOk()->json('data'))->keyBy('metric');
    expect($data['sessions_total']['value'])->toBe(2)->and($data['max_session_volume_kg']['value'])->toEqual(5080)
        ->and($data['max_weight_lifted_kg']['value'])->toEqual(80)->and($data['completed_sets_total']['value'])->toBe(3)
        ->and($data['personal_bests_beaten']['value'])->toBe(1)->and($data['max_weight_lifted_kg']['level'])->toBe(2)
        ->and($data['max_weight_lifted_kg']['next_tier'])->toBe(120);
});

it('takes the greatest single session volume rather than accumulated volume', function () {
    $user = zenithUser();
    fixtureWorkout($user);
    fixtureWorkout($user);
    loginZenith($this, $user);
    $data = collect($this->getJson('/api/v1/zenith/achievements')->assertOk()->json('data'))->keyBy('metric');
    expect($data['max_session_volume_kg']['value'])->toEqual(850)->and($data['sessions_total']['value'])->toBe(2)
        ->and($data['completed_sets_total']['value'])->toBe(4);
});

it('counts each session exercise record improvement once using canonical estimated one rep max', function () {
    $user = zenithUser();
    $exercise = customZenithExercise($user);
    foreach ([[50, 5], [50, 5], [45, 10], [60, 1], [40, 5]] as $index => [$weight, $reps]) {
        $date = '2026-10-0'.($index + 1);
        fixtureWorkout($user, [...workoutDocument($exercise->id, [['set_type' => 'R', 'set_kind' => 'normal', 'weight_kg' => $weight, 'reps' => $reps]]),
            'started_at' => $date.'T10:00:00Z', 'completed_at' => $date.'T11:00:00Z']);
    }
    $body = workoutDocument($exercise->id, [
        ['set_type' => 'W', 'set_kind' => 'normal', 'weight_kg' => 120, 'reps' => 1],
        ['set_type' => 'R', 'set_kind' => 'dropset', 'weight_kg' => 70, 'reps' => 1, 'drops' => [['weight_kg' => 150, 'reps' => 10]]],
    ]);
    $body['exercises'][] = ['exercise_id' => $exercise->id, 'sets' => [['set_type' => 'R', 'set_kind' => 'normal', 'weight_kg' => 65, 'reps' => 10]]];
    $body['exercises'][] = ['exercise_id' => Exercise::query()->where('system_key', 'squat')->sole()->id,
        'sets' => [['set_type' => 'R', 'set_kind' => 'normal', 'weight_kg' => 40, 'reps' => 1]]];
    $body['started_at'] = '2026-10-06T10:00:00Z';
    $body['completed_at'] = '2026-10-06T11:00:00Z';
    fixtureWorkout($user, $body);
    loginZenith($this, $user);
    $data = collect($this->getJson('/api/v1/zenith/achievements')->assertOk()->json('data'))->keyBy('metric');
    // Primera aparición, mejora de 1RM, mejora de peso, dos mejoras en una sesión, primera sentadilla.
    expect($data['personal_bests_beaten']['value'])->toBe(5)->and($data['max_weight_lifted_kg']['value'])->toEqual(70);
});

it('caps high repetitions at thirty while deriving personal record improvements', function () {
    $user = zenithUser();
    foreach ([30, 31, 40] as $reps) {
        fixtureWorkout($user, workoutDocument(null, [['set_type' => 'R', 'set_kind' => 'normal', 'weight_kg' => 50, 'reps' => $reps]]));
    }
    loginZenith($this, $user);
    $data = collect($this->getJson('/api/v1/zenith/achievements')->assertOk()->json('data'))->keyBy('metric');
    expect($data['personal_bests_beaten']['value'])->toBe(1);
});

it('uses best weekly streak as the metric even when current streak is dead', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-18T12:00:00Z'));
    $user = zenithUser();
    foreach (['2026-09-14', '2026-09-21', '2026-09-28', '2026-10-05'] as $date) {
        fixtureWorkout($user, [...workoutDocument(), 'started_at' => $date.'T10:00:00Z', 'completed_at' => $date.'T11:00:00Z']);
        $next = CarbonImmutable::parse($date)->addDay()->toDateString();
        fixtureWorkout($user, [...workoutDocument(), 'started_at' => $next.'T10:00:00Z', 'completed_at' => $next.'T11:00:00Z']);
    }
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/settings', ['weekly_workout_goal' => 2])->assertOk();
    $this->getJson('/api/v1/zenith/streak')->assertJsonPath('data.current_week.alive', false);
    $data = collect($this->getJson('/api/v1/zenith/achievements')->assertOk()->json('data'))->keyBy('metric');
    expect($data['weekly_streak_best']['value'])->toBe(4)->and($data['weekly_streak_best']['level'])->toBe(1);
});

it('synchronizes missed levels idempotently with second precision and retains grants when progress drops', function () {
    config(['zenith.achievements.iron_baptism.tiers' => [1, 2, 3]]);
    $user = zenithUser();
    $workouts = [fixtureWorkout($user), fixtureWorkout($user), fixtureWorkout($user)];
    loginZenith($this, $user);
    $audits = AuditEntry::query()->count();
    $this->getJson('/api/v1/zenith/achievements')->assertOk();
    expect(Achievement::query()->count())->toBe(0);
    $response = $this->postJson('/api/v1/zenith/achievements/sync')->assertOk()->assertJsonCount(5, 'meta.newly_unlocked');
    $sessions = collect($response->json('data'))->keyBy('metric')['sessions_total'];
    expect($sessions['level'])->toBe(3)->and($sessions['next_tier'])->toBeNull()->and($sessions['unlocked'])->toHaveCount(3);
    foreach ($sessions['unlocked'] as $index => $grant) {
        expect($grant['level'])->toBe($index + 1)->and($grant['tier'])->toBe($index + 1)->and($grant['achieved_at'])->toBe('2026-10-13T12:00:00.000000Z');
    }
    $saved = Achievement::query()->orderBy('id')->get()->map->getAttributes()->all();
    $this->travelTo(CarbonImmutable::parse('2026-10-13T14:00:00Z'));
    $second = $this->postJson('/api/v1/zenith/achievements/sync')->assertOk()->assertJsonCount(0, 'meta.newly_unlocked');
    expect($second->json('data'))->toEqual($response->json('data'))->and(Achievement::query()->orderBy('id')->get()->map->getAttributes()->all())->toEqual($saved)
        ->and(AuditEntry::query()->count())->toBe($audits);
    foreach ($workouts as $workout) {
        app(DeleteWorkout::class)->execute($user, $workout->id);
    }
    $decreased = $this->postJson('/api/v1/zenith/achievements/sync')->assertOk()->assertJsonCount(0, 'meta.newly_unlocked');
    $sessions = collect($decreased->json('data'))->keyBy('metric')['sessions_total'];
    expect($sessions['value'])->toBe(0)->and($sessions['level'])->toBe(0)->and($sessions['unlocked'])->toHaveCount(3)
        ->and(Achievement::query()->orderBy('id')->get()->map->getAttributes()->all())->toEqual($saved);
    $this->getJson('/api/v1/zenith/achievements')->assertJsonCount(3, 'data.0.unlocked');
});

it('keeps achievement query counts bounded when sessions and exercises grow', function () {
    $user = zenithUser();
    loginZenith($this, $user);
    $counts = [];
    DB::enableQueryLog();
    try {
        foreach ([false, true] as $large) {
            if ($large) {
                $body = workoutDocument();
                $body['exercises'] = array_fill(0, 10, $body['exercises'][0]);
                fixtureWorkout($user, $body);
                fixtureWorkout($user, $body);
            }
            DB::flushQueryLog();
            $this->getJson('/api/v1/zenith/achievements')->assertOk();
            $counts[] = count(array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'zenith_')));
        }
        expect($counts[0])->toBe($counts[1])->and($counts[1])->toBeLessThanOrEqual(8);
    } finally {
        DB::disableQueryLog();
    }
});
