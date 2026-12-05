<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Zenith\Compliance\Models\WeeklyTarget;
use Zenith\Planning\Models\PlanVersion;
use Zenith\Planning\Models\TrainingSchedule;

require_once __DIR__.'/PlanFixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    // Miércoles 14 de octubre de 2026 en Madrid; el lunes de la semana es el 12.
    $this->travelTo(CarbonImmutable::parse('2026-10-14T10:00:00Z'));
});

/** @return array<string, mixed> */
function weekPlan(?string $routineId, int $days, array $extra = []): array
{
    $week = [];
    for ($day = 0; $day < $days; $day++) {
        $week[(string) ($day + 1)] = $routineId;
    }

    return ['weeks_count' => 1, 'start_date' => '2026-10-12', 'weeks' => [(object) $week], ...$extra];
}

it('stores deload weeks in plans and templates and keeps them when omitted', function () {
    $user = zenithUser();
    $routine = fixtureZenithRoutine($user);
    loginZenith($this, $user);
    $body = planDocument($routine->id);
    $this->putJson('/api/v1/zenith/plan', [...$body, 'deload_weeks' => [1]])->assertOk()->assertJsonPath('data.deload_weeks', [1]);
    $this->putJson('/api/v1/zenith/plan', $body)->assertOk()->assertJsonPath('data.deload_weeks', [1]);
    // Una semana que sale del ciclo deja de ser de descarga.
    $this->putJson('/api/v1/zenith/plan', ['weeks_count' => 1, 'weeks' => [(object) []]])->assertOk()->assertJsonPath('data.deload_weeks', []);
    $this->putJson('/api/v1/zenith/plan', [...$body, 'deload_weeks' => [2]])->assertUnprocessable()->assertJsonValidationErrors('deload_weeks.0');
    $this->putJson('/api/v1/zenith/plan', [...$body, 'deload_weeks' => [0, 0]])->assertUnprocessable()->assertJsonValidationErrors('deload_weeks.0');
    $this->putJson('/api/v1/zenith/plan', [...$body, 'deload_weeks' => ['1']])->assertUnprocessable()->assertJsonValidationErrors('deload_weeks.0');

    $template = $this->postJson('/api/v1/zenith/plan-templates', [...$body, 'name' => 'Ciclo', 'deload_weeks' => [1, 0]])->assertCreated()
        ->assertJsonPath('data.deload_weeks', [0, 1])->json('data');
    $this->getJson('/api/v1/zenith/plan-templates?include=weeks')->assertOk()->assertJsonPath('data.0.weeks.0.1.id', $routine->id)->assertJsonPath('data.0.deload_weeks', [0, 1]);
    $this->getJson('/api/v1/zenith/plan-templates')->assertOk()->assertJsonMissingPath('data.0.weeks')->assertJsonPath('data.0.deload_weeks', [0, 1]);
    $this->getJson('/api/v1/zenith/plan-templates?include=routines')->assertUnprocessable()->assertJsonValidationErrors('include');
    $this->postJson('/api/v1/zenith/plan-templates/'.$template['id'].'/apply')->assertOk()->assertJsonPath('data.deload_weeks', [0, 1])->assertJsonPath('data.pending', null);
    $this->postJson('/api/v1/zenith/plan/save-as-template', ['name' => 'Copia'])->assertCreated()->assertJsonPath('data.deload_weeks', [0, 1]);
});

it('records a baseline and a version from this monday for an immediate change', function () {
    $user = zenithUser();
    $routine = fixtureZenithRoutine($user);
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/plan', weekPlan($routine->id, 3))->assertOk()->assertJsonPath('data.pending', null);
    $versions = $this->getJson('/api/v1/zenith/plan/versions')->assertOk()->assertJsonCount(2, 'data')->json('data');
    expect($versions[0]['effective_from'])->toBe(PlanVersion::BASELINE)->and($versions[0]['weeks'][0])->toEqual(array_fill(0, 7, null))
        ->and($versions[0]['start_date'])->toBe(PlanVersion::BASELINE)
        ->and($versions[1]['effective_from'])->toBe('2026-10-12')->and($versions[1]['weeks'][0]['1'])->toBe($routine->id)
        ->and($versions[1]['deload_weeks'])->toBe([]);
    // A second edition in the same week replaces that week's version and does not add a new baseline.
    $this->putJson('/api/v1/zenith/plan', weekPlan($routine->id, 2))->assertOk();
    $this->getJson('/api/v1/zenith/plan/versions')->assertJsonCount(2, 'data')->assertJsonPath('data.1.weeks.0.3', null);
});

it('defers a change to a future monday, promotes it when due and can discard it before', function () {
    $user = zenithUser();
    $routine = fixtureZenithRoutine($user);
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/plan', weekPlan($routine->id, 3))->assertOk();
    $plan = $this->putJson('/api/v1/zenith/plan', weekPlan($routine->id, 4, ['effective_from' => '2026-10-19', 'deload_weeks' => [0]]))->assertOk()
        ->assertJsonPath('data.weeks.0.4', null)->assertJsonPath('data.deload_weeks', [])
        ->assertJsonPath('data.pending.effective_from', '2026-10-19')->assertJsonPath('data.pending.weeks.0.4.id', $routine->id)
        ->assertJsonPath('data.pending.deload_weeks', [0])->json('data');
    expect($this->getJson('/api/v1/zenith/plan')->json('data'))->toEqual($plan);
    $this->getJson('/api/v1/zenith/plan/day?date=2026-10-15')->assertJsonPath('data.routine', null);
    $this->getJson('/api/v1/zenith/plan/versions')->assertJsonCount(3, 'data')->assertJsonPath('data.2.effective_from', '2026-10-19');

    // Moving the pending change to another monday removes its old version.
    $this->putJson('/api/v1/zenith/plan', weekPlan($routine->id, 5, ['effective_from' => '2026-10-26']))->assertOk()->assertJsonPath('data.pending.effective_from', '2026-10-26');
    $this->getJson('/api/v1/zenith/plan/versions')->assertJsonCount(3, 'data')->assertJsonPath('data.2.effective_from', '2026-10-26');
    expect(TrainingSchedule::query()->where('kind', 'pending')->count())->toBe(1);

    // Discarding it keeps the active plan and its versions up to this week.
    $this->deleteJson('/api/v1/zenith/plan/pending')->assertOk()->assertJsonPath('data.pending', null)->assertJsonPath('data.weeks.0.3.id', $routine->id);
    $this->getJson('/api/v1/zenith/plan/versions')->assertJsonCount(2, 'data');
    $this->deleteJson('/api/v1/zenith/plan/pending')->assertOk();

    // When the monday arrives, the pending plan becomes the active one.
    $this->putJson('/api/v1/zenith/plan', weekPlan($routine->id, 4, ['effective_from' => '2026-10-19']))->assertOk();
    $this->travelTo(CarbonImmutable::parse('2026-10-19T08:00:00Z'));
    $this->getJson('/api/v1/zenith/plan')->assertOk()->assertJsonPath('data.pending', null)->assertJsonPath('data.weeks.0.4.id', $routine->id);
    expect(TrainingSchedule::query()->where('kind', 'pending')->exists())->toBeFalse()
        ->and(TrainingSchedule::query()->where('kind', 'active')->count())->toBe(1);
    $this->getJson('/api/v1/zenith/plan/versions')->assertJsonCount(3, 'data');
});

it('applies an effective_from that already arrived immediately and validates it', function () {
    $user = zenithUser();
    $routine = fixtureZenithRoutine($user);
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/plan', weekPlan($routine->id, 3, ['effective_from' => '2026-10-05']))->assertOk()
        ->assertJsonPath('data.pending', null)->assertJsonPath('data.weeks.0.3.id', $routine->id);
    $this->getJson('/api/v1/zenith/plan/versions')->assertJsonPath('data.1.effective_from', '2026-10-12');
    $this->putJson('/api/v1/zenith/plan', weekPlan($routine->id, 3, ['effective_from' => '2026-10-20']))->assertUnprocessable()->assertJsonValidationErrors('effective_from');
    $this->putJson('/api/v1/zenith/plan', weekPlan($routine->id, 3, ['effective_from' => 'lunes']))->assertUnprocessable()->assertJsonValidationErrors('effective_from');
});

it('defers the first change of an account without plan, leaving an empty active plan', function () {
    $user = zenithUser();
    $routine = fixtureZenithRoutine($user);
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/plan', weekPlan($routine->id, 3, ['effective_from' => '2026-10-19']))->assertOk()
        ->assertJsonPath('data.weeks.0.1', null)->assertJsonPath('data.pending.weeks.0.1.id', $routine->id);
    $this->getJson('/api/v1/zenith/plan/versions')->assertJsonCount(2, 'data')->assertJsonPath('data.0.effective_from', PlanVersion::BASELINE);
});

it('keeps deleted routines out of a promoted plan', function () {
    $user = zenithUser();
    $routine = fixtureZenithRoutine($user);
    $other = fixtureZenithRoutine($user);
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/plan', ['weeks_count' => 1, 'start_date' => '2026-10-12', 'weeks' => [(object) ['1' => $routine->id, '2' => $other->id]], 'effective_from' => '2026-10-19'])->assertOk();
    $this->deleteJson('/api/v1/zenith/routines/'.$other->id)->assertNoContent();
    $this->travelTo(CarbonImmutable::parse('2026-10-19T08:00:00Z'));
    $this->getJson('/api/v1/zenith/plan')->assertOk()->assertJsonPath('data.weeks.0.1.id', $routine->id)->assertJsonPath('data.weeks.0.2', null);
});

it('promotes a due pending plan before saving the current plan as a template', function () {
    $user = zenithUser();
    $oldRoutine = fixtureZenithRoutine($user);
    $newRoutine = fixtureZenithRoutine($user);
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/plan', weekPlan($oldRoutine->id, 2))->assertOk();
    $this->putJson('/api/v1/zenith/plan', [
        'weeks_count' => 2,
        'start_date' => '2026-10-19',
        'weeks' => [
            (object) ['1' => $newRoutine->id, '3' => $newRoutine->id, '5' => $newRoutine->id],
            (object) ['2' => $newRoutine->id],
        ],
        'deload_weeks' => [1],
        'effective_from' => '2026-10-19',
    ])->assertOk();

    $this->travelTo(CarbonImmutable::parse('2026-10-19T08:00:00Z'));
    $this->postJson('/api/v1/zenith/plan/save-as-template', ['name' => 'Plan vigente'])
        ->assertCreated()
        ->assertJsonPath('data.weeks_count', 2)
        ->assertJsonPath('data.assigned_days_count', 4)
        ->assertJsonPath('data.deload_weeks', [1])
        ->assertJsonPath('data.weeks.0.1.id', $newRoutine->id)
        ->assertJsonPath('data.weeks.0.2', null)
        ->assertJsonPath('data.weeks.1.2.id', $newRoutine->id);

    expect(TrainingSchedule::query()->where('user_id', $user->id)->where('kind', 'pending')->exists())->toBeFalse()
        ->and(WeeklyTarget::query()->where('user_id', $user->id)->where('week_start', '2026-10-19')->sole()->goal)->toBe(3);
});
