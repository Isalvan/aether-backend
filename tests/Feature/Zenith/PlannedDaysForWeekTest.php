<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Zenith\Compliance\Actions\EvaluateWeek;
use Zenith\Compliance\Actions\SnapshotWeeklyTarget;
use Zenith\Compliance\Models\WeeklyTarget;
use Zenith\Planning\Actions\PlannedDaysForWeek;
use Zenith\Planning\Actions\SavePlan;
use Zenith\Planning\Actions\ScheduleTemplates;
use Zenith\Planning\Actions\WriteScheduleDocument;
use Zenith\Settings\Actions\UpdateSettings;
use Zenith\Settings\Models\UserSettings;

require_once __DIR__.'/ComplianceFixtures.php';
require_once __DIR__.'/ImportFixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-14T12:00:00Z'));
});

afterEach(function () {
    cleanupZenithImportFiles($this);
});

it('cuenta cada fila de día del plan activo e ignora las plantillas y otras cuentas', function () {
    $user = zenithUser();
    $plan = fixtureTrainingPlan($user, [3]);
    fixtureTrainingPlan(zenithUser(), [7]);
    app(ScheduleTemplates::class)->create($user, ['name' => 'Plantilla sintética', 'weeks_count' => 1,
        'weeks' => [array_fill(0, 7, $plan->days->first()->routine_id)]]);
    expect(app(PlannedDaysForWeek::class)->execute($user->id, '2026-10-18'))->toBe(3)
        ->and(app(SnapshotWeeklyTarget::class)->execute($user->id)->goal)->toBe(3);
});

it('usa el lunes de cada semana para calcular la rotación y respeta la semana manual', function () {
    $user = zenithUser();
    $plan = fixtureTrainingPlan($user, [1, 5, 0], '2026-10-14');
    $days = app(PlannedDaysForWeek::class);
    expect($days->execute($user->id, '2026-10-18'))->toBe(1)
        ->and($days->execute($user->id, '2026-10-25'))->toBe(5)
        ->and($days->execute($user->id, '2026-11-01'))->toBe(0)
        ->and($days->execute($user->id, '2026-11-08'))->toBe(1);
    $plan->manual_active_week = 1;
    $plan->save();
    expect($days->execute($user->id, '2026-10-18'))->toBe(5);
    $this->travelTo(CarbonImmutable::parse('2026-11-02T12:00:00Z'));
    $plan->manual_active_week = null;
    $plan->save();
    $evaluate = app(EvaluateWeek::class);
    expect($evaluate->execute($user->id, '2026-10-12')->goal)->toBe(1)
        ->and($evaluate->execute($user->id, '2026-10-19')->goal)->toBe(5)
        ->and($evaluate->execute($user->id, '2026-10-26')->goal)->toBe(0);
});

it('sin plan o con una semana vacía fija cero y nunca declara déficit', function (bool $withPlan) {
    $user = zenithUser();
    if ($withPlan) {
        fixtureTrainingPlan($user, [0]);
    } else {
        app(ScheduleTemplates::class)->create($user, ['name' => 'Descanso sintético', 'weeks_count' => 1, 'weeks' => [[]]]);
    }
    $this->travelTo(CarbonImmutable::parse('2026-10-20T12:00:00Z'));
    expect(app(PlannedDaysForWeek::class)->execute($user->id, '2026-10-12'))->toBe(0)
        ->and(app(EvaluateWeek::class)->execute($user->id, '2026-10-12')->payload())
        ->toMatchArray(['goal' => 0, 'effective_target' => 0, 'shortfall' => 0, 'status' => 'protected']);
    expect(DB::table('outbox_messages')->count())->toBe(0);
    loginZenith($this, $user);
    $this->getJson('/api/v1/zenith/streak')->assertOk()->assertJsonPath('data.weekly_goal', 0)
        ->assertJsonPath('data.current_week.bridge', true)->assertJsonPath('data.current_week.alive', true);
})->with([false, true]);

it('la primera creación de un plan conserva el objetivo cero de la semana sin plan', function () {
    $user = zenithUser();
    $routine = fixtureZenithRoutine($user);
    app(SavePlan::class)->execute($user, ['weeks_count' => 1, 'weeks' => [[1 => $routine->id, 4 => $routine->id]]]);
    expect(WeeklyTarget::query()->sole()->goal)->toBe(0);
    $this->travelTo(CarbonImmutable::parse('2026-10-19T12:00:00Z'));
    expect(app(EvaluateWeek::class)->execute($user->id, '2026-10-19')->goal)->toBe(2);
});

it('conserva el objetivo anterior al aplicar una plantilla a mitad de semana', function (int $nextGoal) {
    $user = zenithUser();
    $plan = fixtureTrainingPlan($user, [4]);
    $templates = app(ScheduleTemplates::class);
    $template = $templates->create($user, ['name' => 'Plantilla sintética', 'weeks_count' => 1,
        'weeks' => [array_fill(0, $nextGoal, $plan->days->first()->routine_id)]]);
    expect(WeeklyTarget::query()->count())->toBe(0);
    loginZenith($this, $user);
    $this->postJson('/api/v1/zenith/plan-templates/'.$template->id.'/apply')->assertOk();
    expect(WeeklyTarget::query()->sole()->goal)->toBe(4)
        ->and(app(EvaluateWeek::class)->execute($user->id, '2026-10-12')->goal)->toBe(4);
    $this->getJson('/api/v1/zenith/streak')->assertOk()->assertJsonPath('data.weekly_goal', 4);
    $this->travelTo(CarbonImmutable::parse('2026-10-19T12:00:00Z'));
    expect(app(EvaluateWeek::class)->execute($user->id, '2026-10-19')->goal)->toBe($nextGoal);
    $this->getJson('/api/v1/zenith/streak')->assertOk()->assertJsonPath('data.weekly_goal', $nextGoal);
})->with([0, 1, 7]);

it('protege la escritura directa del documento y revierte la instantánea junto con el plan', function () {
    $user = zenithUser();
    $plan = fixtureTrainingPlan($user, [4]);
    expect(function () use ($user, $plan) {
        DB::transaction(function () use ($user, $plan): void {
            $user->newQuery()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            app(WriteScheduleDocument::class)->execute($plan, ['weeks_count' => 1, 'weeks' => [[]]]);
            expect(WeeklyTarget::query()->sole()->goal)->toBe(4);
            throw new RuntimeException('Fallo sintético tras guardar el plan.');
        });
    })->toThrow(RuntimeException::class);
    expect(WeeklyTarget::query()->count())->toBe(0)
        ->and(app(PlannedDaysForWeek::class)->execute($user->id, '2026-10-12'))->toBe(4);
});

it('no toma instantáneas al actualizar ajustes o importar el antiguo objetivo', function () {
    $user = zenithUser();
    fixtureTrainingPlan($user, [3]);
    app(UpdateSettings::class)->execute($user, ['weight_unit' => 'lb']);
    $export = emptyZenithImportExport();
    $export['collections']['user_settings'] = ['id' => 'synthetic-owner', 'weeklyTarget' => 'inválido e ignorado'];
    $report = runZenithImport($this, $user, $export);
    expect(WeeklyTarget::query()->count())->toBe(0)->and($report['issues'])->toBe([])
        ->and(app(PlannedDaysForWeek::class)->execute($user->id, '2026-10-12'))->toBe(3);
    $before = UserSettings::query()->sole()->getAttributes();
    $this->travel(1)->hours();
    $export['collections']['user_settings']['weeklyTarget'] = 20;
    $second = runZenithImport($this, $user, $export);
    expect($second['issues'])->toBe([])->and($second['collections']['user_settings']['unchanged'])->toBe(1)
        ->and(UserSettings::query()->sole()->getAttributes())->toEqual($before);
});

it('ignora rutinas borradas lógicamente al calcular días planificados sin alterar instantáneas ya fijadas', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-05T10:00:00Z'));
    $user = zenithUser();
    $kept = fixtureZenithRoutine($user);
    $deleted = fixtureZenithRoutine($user);
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/plan', ['weeks_count' => 1, 'start_date' => '2026-10-05',
        'weeks' => [(object) ['1' => $kept->id, '3' => $deleted->id, '5' => $deleted->id]]])->assertOk();

    // Se fija la instantánea de la semana del 12 antes de borrar la rutina.
    $this->travelTo(CarbonImmutable::parse('2026-10-12T10:00:00Z'));
    expect(app(SnapshotWeeklyTarget::class)->execute($user->id, '2026-10-12')->goal)->toBe(3);

    $this->deleteJson('/api/v1/zenith/routines/'.$deleted->id)->assertNoContent();
    $this->getJson('/api/v1/zenith/plan')->assertOk()
        ->assertJsonPath('data.weeks.0.1.id', $kept->id)
        ->assertJsonPath('data.weeks.0.3', null)
        ->assertJsonPath('data.weeks.0.5', null);

    $plannedDays = app(PlannedDaysForWeek::class);
    expect($plannedDays->execute($user->id, '2026-10-19'))->toBe(1)
        ->and($plannedDays->dates($user->id, '2026-10-19'))->toBe(['2026-10-19']);

    // La semana ya fijada conserva su instantánea; la siguiente toma solo las asignaciones válidas.
    expect(WeeklyTarget::query()->where('user_id', $user->id)->where('week_start', '2026-10-12')->sole()->goal)->toBe(3)
        ->and(app(EvaluateWeek::class)->execute($user->id, '2026-10-12')->goal)->toBe(3);

    $this->travelTo(CarbonImmutable::parse('2026-10-19T12:00:00Z'));
    expect(app(EvaluateWeek::class)->execute($user->id, '2026-10-19')->goal)->toBe(1);
    $this->getJson('/api/v1/zenith/streak')->assertOk()->assertJsonPath('data.weekly_goal', 1);
});
