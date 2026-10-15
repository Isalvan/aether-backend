<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Zenith\Compliance\Models\WeeklyTarget;

require_once __DIR__.'/ComplianceFixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-14T12:00:00Z'));
});

it('calcula cada objetivo del ciclo del plan al no existir instantáneas', function () {
    $user = zenithUser();
    fixtureTrainingPlan($user, [1, 3, 2], '2026-09-28');
    foreach (['2026-09-28', '2026-10-05', '2026-10-06', '2026-10-07', '2026-10-12', '2026-10-13'] as $date) {
        complianceWorkout($user, $date);
    }
    loginZenith($this, $user);
    $this->getJson('/api/v1/zenith/streak')->assertOk()->assertJsonPath('data.weekly_goal', 2)
        ->assertJsonPath('data.current_days', 6)->assertJsonPath('data.current_weeks', 3)->assertJsonPath('data.best_weeks', 3);
    expect(WeeklyTarget::query()->count())->toBe(0);
});

it('una semana de vacaciones sin días en el plan no rompe la racha ni la incrementa', function () {
    $user = zenithUser();
    fixtureTrainingPlan($user, [2, 0, 2], '2026-09-28');
    foreach (['2026-09-28', '2026-09-29', '2026-10-12', '2026-10-13'] as $date) {
        complianceWorkout($user, $date);
    }
    loginZenith($this, $user);
    $this->getJson('/api/v1/zenith/streak')->assertOk()->assertJsonPath('data.weekly_goal', 2)
        ->assertJsonPath('data.current_days', 4)->assertJsonPath('data.current_weeks', 2)->assertJsonPath('data.best_weeks', 2);
});

it('prefiere las instantáneas de cada semana incluso cuando su objetivo es cero', function () {
    $user = zenithUser();
    fixtureTrainingPlan($user, [7]);
    foreach (['2026-09-28', '2026-10-12'] as $date) {
        complianceWorkout($user, $date);
        WeeklyTarget::query()->create(['user_id' => $user->id, 'week_start' => $date, 'goal' => 1]);
    }
    WeeklyTarget::query()->create(['user_id' => $user->id, 'week_start' => '2026-10-05', 'goal' => 0]);
    $other = zenithUser();
    WeeklyTarget::query()->create(['user_id' => $other->id, 'week_start' => '2026-10-12', 'goal' => 7]);
    loginZenith($this, $user);
    $this->getJson('/api/v1/zenith/streak')->assertOk()->assertJsonPath('data.weekly_goal', 1)
        ->assertJsonPath('data.current_days', 2)->assertJsonPath('data.current_weeks', 2)->assertJsonPath('data.best_weeks', 2);
});
