<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Accounts\Models\UserPreference;
use Zenith\Compliance\Actions\EvaluateWeek;
use Zenith\Compliance\Actions\SnapshotWeeklyTarget;
use Zenith\Compliance\Models\WeeklyTarget;
use Zenith\Planning\Actions\SavePlan;

require_once __DIR__.'/ComplianceFixtures.php';
require_once __DIR__.'/ImportFixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-12 00:00:00', 'Europe/Madrid'));
});

afterEach(function () {
    cleanupZenithImportFiles($this);
});

it('fija el objetivo del lunes y aplaza las subidas y bajadas hasta la semana siguiente', function (int $nextGoal) {
    $user = zenithUser();
    $plan = fixtureTrainingPlan($user, [4]);
    $evaluate = app(EvaluateWeek::class);
    expect($evaluate->execute($user->id, '2026-10-12')->goal)->toBe(4);
    $this->travelTo(CarbonImmutable::parse('2026-10-14T12:00:00Z'));
    app(SavePlan::class)->execute($user, ['weeks_count' => 1, 'weeks' => [array_fill(0, $nextGoal, $plan->days->first()->routine_id)]]);
    expect($evaluate->execute($user->id, '2026-10-12')->goal)->toBe(4);
    $this->travelTo(CarbonImmutable::parse('2026-10-19 00:00:00', 'Europe/Madrid'));
    expect($evaluate->execute($user->id, '2026-10-19')->goal)->toBe($nextGoal)
        ->and(WeeklyTarget::query()->where('user_id', $user->id)->count())->toBe(2);
})->with([0, 1, 7]);

it('conserva el objetivo vigente antes del primer cambio HTTP aunque aún no hubiera evaluación', function (int $nextGoal) {
    $this->travelTo(CarbonImmutable::parse('2026-10-14T12:00:00Z'));
    $user = zenithUser();
    $plan = fixtureTrainingPlan($user, [4]);
    $routineId = $plan->days->first()->routine_id;
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/plan', ['weeks_count' => 1, 'weeks' => [(object) array_fill(0, $nextGoal, $routineId)]])->assertOk();
    $this->putJson('/api/v1/zenith/plan', ['weeks_count' => 1, 'weeks' => [(object) array_fill(0, 3, $routineId)]])->assertOk();
    expect(WeeklyTarget::query()->sole()->goal)->toBe(4)
        ->and(WeeklyTarget::query()->sole()->week_start->toDateString())->toBe('2026-10-12');
    $this->getJson('/api/v1/zenith/streak')->assertOk()->assertJsonPath('data.weekly_goal', 4);
    $this->travelTo(CarbonImmutable::parse('2026-10-19T12:00:00Z'));
    expect(app(EvaluateWeek::class)->execute($user->id, '2026-10-19')->goal)->toBe(3);
    $this->getJson('/api/v1/zenith/streak')->assertOk()->assertJsonPath('data.weekly_goal', 3);
})->with([0, 1, 7]);

it('conserva también el objetivo anterior cuando lo cambia el importador', function (int $nextGoal) {
    $this->travelTo(CarbonImmutable::parse('2026-10-15T12:00:00Z'));
    $user = zenithUser();
    complianceGoal($user, 4);
    $export = zenithImportExport(false);
    $export['collections']['weekly_plan'] = ['id' => 'synthetic-owner', 'weeksCount' => 1, 'startDate' => '2026-10-12',
        'weeks' => [(object) array_fill(0, $nextGoal, 'routine-source')]];
    runZenithImport($this, $user, $export);
    expect(app(EvaluateWeek::class)->execute($user->id, '2026-10-12')->goal)->toBe(4);
    $this->travelTo(CarbonImmutable::parse('2026-10-19T12:00:00Z'));
    expect(app(EvaluateWeek::class)->execute($user->id, '2026-10-19')->goal)->toBe($nextGoal);
})->with([0, 1, 7]);

it('ancla la instantánea al lunes local aunque todavía sea domingo en UTC', function () {
    $user = zenithUser();
    $plan = fixtureTrainingPlan($user, [4]);
    UserPreference::query()->create(['user_id' => $user->id, 'timezone' => 'Pacific/Auckland', 'locale' => 'es-ES', 'theme' => 'system']);
    $this->travelTo(CarbonImmutable::parse('2026-10-11T11:00:00Z'));
    app(SavePlan::class)->execute($user, ['weeks_count' => 1, 'weeks' => [array_fill(0, 7, $plan->days->first()->routine_id)]]);
    expect(WeeklyTarget::query()->sole()->week_start->toDateString())->toBe('2026-10-12')
        ->and(WeeklyTarget::query()->sole()->goal)->toBe(4);
});

it('no fija objetivos futuros y usa el plan vigente al evaluar historia sin instantánea', function () {
    $user = zenithUser();
    complianceGoal($user, 3);
    expect(app(SnapshotWeeklyTarget::class)->execute($user->id, '2020-01-01')->goal)->toBe(3);
    expect(fn () => app(SnapshotWeeklyTarget::class)->execute($user->id, '2026-10-19'))->toThrow(InvalidArgumentException::class);
    expect(WeeklyTarget::query()->count())->toBe(1);
});
