<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Platform\Accounts\Models\UserPreference;
use Zenith\Streak\Actions\PutProtection;

require_once __DIR__.'/PlanFixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-13T12:00:00Z'));
});

it('cuenta fechas locales distintas de fuerza completada e ignora cardio cancelaciones y borradores', function () {
    $user = zenithUser();
    fixtureTrainingPlan($user, [4]);
    fixtureWorkout($user);
    fixtureWorkout($user);
    app(PutProtection::class)->execute($user, '2026-10-12', ['reason' => 'sick']);
    app(PutProtection::class)->execute($user, '2026-10-14', ['reason' => 'vacation']);
    loginZenith($this, $user);
    $this->postJson('/api/v1/zenith/workouts/cardio', ['activity_type' => 'walking', 'started_at' => '2026-10-13T10:00:00Z', 'duration_seconds' => 1800])->assertCreated();
    $id = $this->postJson('/api/v1/zenith/workouts')->assertCreated()->json('data.id');
    $this->getJson('/api/v1/zenith/streak')->assertOk()->assertJsonPath('data.today', '2026-10-13')->assertJsonPath('data.weekly_goal', 4)
        ->assertJsonPath('data.current_days', 1)->assertJsonPath('data.current_week.training_days', 1)->assertJsonPath('data.current_week.protected_days', 0)
        ->assertJsonPath('data.current_week.days.0.trained', true)->assertJsonPath('data.current_week.days.0.protected', false)
        ->assertJsonPath('data.current_week.days.1.trained', false)->assertJsonPath('data.current_week.days.2.future', true);
    $this->postJson('/api/v1/zenith/workouts/'.$id.'/cancel')->assertOk();
    $this->getJson('/api/v1/zenith/streak')->assertJsonPath('data.current_days', 1);
});

it('usa la zona de la cuenta cerca de medianoche UTC y la fecha local guardada', function (string $timezone, string $today, string $localDate) {
    $this->travelTo(CarbonImmutable::parse('2026-10-13T23:30:00Z'));
    $user = zenithUser();
    fixtureTrainingPlan($user, [4]);
    UserPreference::query()->create(['user_id' => $user->id, 'locale' => 'es-ES', 'timezone' => $timezone, 'theme' => 'system']);
    fixtureWorkout($user, [...workoutDocument(), 'started_at' => '2026-10-12T23:10:00Z', 'completed_at' => '2026-10-12T23:20:00Z']);
    loginZenith($this, $user);
    $this->getJson('/api/v1/zenith/streak')->assertOk()->assertJsonPath('data.today', $today)->assertJsonPath('data.current_days', 1);
    $this->getJson('/api/v1/zenith/plan/day?date='.$localDate)->assertJsonPath('data.completed', true);
})->with([['Europe/Madrid', '2026-10-14', '2026-10-13'], ['America/New_York', '2026-10-13', '2026-10-12']]);

it('calcula la racha actual y la mejor con el objetivo del plan y el historial local', function () {
    $user = zenithUser();
    fixtureTrainingPlan($user, [2]);
    foreach (['2026-09-21', '2026-09-22', '2026-09-28', '2026-09-29', '2026-10-12'] as $date) {
        fixtureWorkout($user, [...workoutDocument(), 'started_at' => $date.'T10:00:00Z', 'completed_at' => $date.'T11:00:00Z']);
    }
    app(PutProtection::class)->execute($user, '2026-10-05', ['reason' => 'vacation']);
    app(PutProtection::class)->execute($user, '2026-10-06', ['reason' => 'vacation']);
    loginZenith($this, $user);
    $this->getJson('/api/v1/zenith/streak')->assertJsonPath('data.weekly_goal', 2)->assertJsonPath('data.current_days', 5)
        ->assertJsonPath('data.current_weeks', 2)->assertJsonPath('data.best_weeks', 2);
});

it('mantiene un número fijo de consultas Zenith al crecer el historial de racha', function () {
    $user = zenithUser();
    fixtureTrainingPlan($user, [4]);
    loginZenith($this, $user);
    $counts = [];
    DB::enableQueryLog();
    try {
        foreach ([false, true] as $large) {
            if ($large) {
                foreach (['2024-01-01', '2025-01-01', '2026-01-01', '2026-10-12'] as $date) {
                    fixtureWorkout($user, [...workoutDocument(), 'started_at' => $date.'T10:00:00Z', 'completed_at' => $date.'T11:00:00Z']);
                    app(PutProtection::class)->execute($user, $date, ['reason' => 'other']);
                }
            }
            DB::flushQueryLog();
            $this->getJson('/api/v1/zenith/streak')->assertOk();
            $counts[] = count(array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'zenith_')));
        }
        expect($counts[0])->toBe($counts[1])->and($counts[1])->toBeLessThanOrEqual(5);
    } finally {
        DB::disableQueryLog();
    }
});
