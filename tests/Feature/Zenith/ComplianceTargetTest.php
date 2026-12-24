<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Accounts\Models\UserPreference;
use Platform\Events\Models\OutboxMessage;
use Zenith\Compliance\Actions\EvaluateWeek;
use Zenith\Compliance\Actions\SnapshotWeeklyTarget;
use Zenith\Compliance\Models\WeeklyTarget;
use Zenith\Planning\Actions\SavePlan;
use Zenith\Planning\Models\TrainingSchedule;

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

it('promueve un plan pendiente vencido antes de fijar el objetivo semanal y evita multas del plan anterior', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-14T12:00:00Z'));
    $user = zenithUser();
    $routine = fixtureZenithRoutine($user);
    $save = app(SavePlan::class);
    $save->execute($user, ['weeks_count' => 1, 'start_date' => '2026-10-12', 'weeks' => [[1 => $routine->id, 2 => $routine->id, 3 => $routine->id, 4 => $routine->id]]]);
    $save->execute($user, ['weeks_count' => 1, 'start_date' => '2026-10-19', 'weeks' => [[1 => $routine->id]], 'effective_from' => '2026-10-19']);

    // Al vencer la semana del 19 sin haber consultado el plan antes, se evalúa con el plan entrante (1 día).
    $this->travelTo(CarbonImmutable::parse('2026-10-27T12:00:00Z'));
    complianceWorkout($user, '2026-10-19');
    $state = app(EvaluateWeek::class)->execute($user->id, '2026-10-19');

    expect($state->payload())->toMatchArray(['goal' => 1, 'effective_target' => 1, 'training_days' => 1, 'shortfall' => 0, 'status' => 'met'])
        ->and(WeeklyTarget::query()->where('user_id', $user->id)->where('week_start', '2026-10-19')->sole()->goal)->toBe(1)
        ->and(OutboxMessage::query()->where('event_name', 'zenith.compliance.shortfall_declared')->count())->toBe(0)
        ->and(TrainingSchedule::query()->where('user_id', $user->id)->where('kind', 'pending')->exists())->toBeFalse();
});

it('la promoción de un plan pendiente fija la instantánea semanal con el plan entrante', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-14T12:00:00Z'));
    $user = zenithUser();
    $routine = fixtureZenithRoutine($user);
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/plan', ['weeks_count' => 1, 'start_date' => '2026-10-12',
        'weeks' => [(object) ['1' => $routine->id, '2' => $routine->id, '3' => $routine->id, '4' => $routine->id]]])->assertOk();
    $this->putJson('/api/v1/zenith/plan', ['weeks_count' => 1, 'start_date' => '2026-10-19',
        'weeks' => [(object) ['1' => $routine->id]], 'effective_from' => '2026-10-19'])->assertOk();

    $this->travelTo(CarbonImmutable::parse('2026-10-19T08:00:00Z'));
    $this->getJson('/api/v1/zenith/plan')->assertOk()->assertJsonPath('data.pending', null)->assertJsonPath('data.weeks.0.1.id', $routine->id);
    expect(WeeklyTarget::query()->where('user_id', $user->id)->where('week_start', '2026-10-19')->sole()->goal)->toBe(1);

    // Un cambio inmediato posterior conserva el objetivo del plan entrante (1), no el del plan sustituido (4).
    $this->travelTo(CarbonImmutable::parse('2026-10-21T12:00:00Z'));
    $this->putJson('/api/v1/zenith/plan', ['weeks_count' => 1, 'start_date' => '2026-10-19',
        'weeks' => [(object) ['1' => $routine->id, '2' => $routine->id, '3' => $routine->id, '4' => $routine->id, '5' => $routine->id]]])->assertOk();
    expect(app(EvaluateWeek::class)->execute($user->id, '2026-10-19')->goal)->toBe(1);
});
