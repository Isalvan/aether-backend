<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Accounts\Models\UserPreference;
use Platform\Audit\Models\AuditEntry;
use Zenith\Planning\Actions\SavePlan;
use Zenith\Planning\Models\TrainingSchedule;
use Zenith\Planning\Models\TrainingScheduleDay;

require_once __DIR__.'/PlanFixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-13T23:30:00Z'));
});

it('reads an empty default plan using local today without persisting anything', function () {
    $user = zenithUser();
    loginZenith($this, $user);
    $response = $this->getJson('/api/v1/zenith/plan')->assertOk()->assertExactJson(['data' => [
        'weeks_count' => 1, 'start_date' => '2026-10-14', 'manual_active_week' => null,
        'weeks' => [array_fill(0, 7, null)], 'deload_weeks' => [], 'active_week_index' => 0, 'updated_at' => null, 'pending' => null,
    ]]);
    expect(json_decode($response->getContent())->data->weeks[0])->toBeInstanceOf(stdClass::class)
        ->and(TrainingSchedule::query()->count())->toBe(0)->and(UserPreference::query()->whereKey($user->id)->exists())->toBeFalse();
    $this->getJson('/api/v1/zenith/plan/day?date=2025-12-31')->assertOk()->assertJsonPath('data.routine', null)->assertJsonPath('data.completed', false);
});

it('replaces and rereads all weeks atomically while protecting ownership and audit fields', function () {
    $user = zenithUser();
    $routine = fixtureZenithRoutine($user);
    $other = zenithUser();
    loginZenith($this, $user);
    $beforeAudits = AuditEntry::query()->count();
    $body = planDocument($routine->id);
    $injectedId = (string) Str::uuid7();
    $result = $this->putJson('/api/v1/zenith/plan', $body + ['id' => $injectedId, 'user_id' => $other->id, 'kind' => 'template', 'created_at' => '1900-01-01', 'updated_at' => '1900-01-01'])
        ->assertOk()->assertJsonPath('data.weeks_count', 2)->assertJsonPath('data.start_date', '2026-10-12')->assertJsonPath('data.weeks.0.1.id', $routine->id)
        ->assertJsonPath('data.weeks.0.2', null)->assertJsonPath('data.weeks.1.0.name', $routine->name)->json('data');
    expect($this->getJson('/api/v1/zenith/plan')->assertOk()->json('data'))->toEqual($result);
    $schedule = TrainingSchedule::query()->sole();
    expect($schedule->user_id)->toBe($user->id)->and($schedule->kind)->toBe('active')->and($schedule->id)->not->toBe($injectedId)
        ->and($schedule->created_at->toDateString())->toBe('2026-10-13')
        ->and(TrainingScheduleDay::query()->count())->toBe(4)->and(AuditEntry::query()->count())->toBe($beforeAudits);
    $this->putJson('/api/v1/zenith/plan', ['weeks_count' => 1, 'weeks' => [(object) []], 'manual_active_week' => 0])
        ->assertOk()->assertJsonPath('data.start_date', '2026-10-12')->assertJsonPath('data.manual_active_week', 0);
    $this->putJson('/api/v1/zenith/plan', ['weeks_count' => 1, 'weeks' => [(object) []]])->assertOk()->assertJsonPath('data.manual_active_week', null);
    expect(TrainingSchedule::query()->sole()->id)->toBe($schedule->id)->and(TrainingScheduleDay::query()->count())->toBe(0);
});

it('keeps the whole existing plan when any routine reference is invalid', function () {
    $user = zenithUser();
    $routine = fixtureZenithRoutine($user);
    $schedule = app(SavePlan::class)->execute($user, ['weeks_count' => 1, 'weeks' => [[1 => $routine->id]], 'manual_active_week' => 0]);
    $before = $schedule->fresh()->getAttributes();
    loginZenith($this, $user);
    $body = planDocument($routine->id);
    $body['weeks'][1] = (object) ['6' => (string) Str::uuid7()];
    $this->putJson('/api/v1/zenith/plan', $body)->assertUnprocessable()->assertJsonValidationErrors('weeks.1.6');
    expect($schedule->fresh()->getAttributes())->toEqual($before)->and(TrainingScheduleDay::query()->count())->toBe(1);
});

it('returns null for deleted or foreign routines even in persisted corrupt references', function () {
    $user = zenithUser();
    $routine = fixtureZenithRoutine($user);
    $foreign = fixtureZenithRoutine(zenithUser());
    app(SavePlan::class)->execute($user, ['weeks_count' => 1, 'weeks' => [[1 => $routine->id, 2 => $routine->id]]]);
    DB::table('zenith_training_schedule_days')->where('day_of_week', 2)->update(['routine_id' => $foreign->id]);
    $routine->delete();
    loginZenith($this, $user);
    $this->getJson('/api/v1/zenith/plan')->assertOk()->assertJsonPath('data.weeks.0.1', null)->assertJsonPath('data.weeks.0.2', null);
    $this->getJson('/api/v1/zenith/plan/day?date=2026-10-13')->assertJsonPath('data.routine', null);
    $this->postJson('/api/v1/zenith/plan/save-as-template', ['name' => 'Sin referencias'])->assertCreated()->assertJsonPath('data.assigned_days_count', 0);
});

it('allows owned archived routines but rejects their identifiers after logical deletion', function () {
    $user = zenithUser();
    $routine = fixtureZenithRoutine($user);
    $routine->is_active = false;
    $routine->save();
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/plan', planDocument($routine->id))->assertOk()->assertJsonPath('data.weeks.0.1.id', $routine->id);
    $routine->delete();
    $this->putJson('/api/v1/zenith/plan', planDocument($routine->id))->assertUnprocessable()->assertJsonValidationErrors('weeks.0.1');
});

it('validates complete plan shapes without partial writes', function (array $body, string $field) {
    loginZenith($this, zenithUser());
    $this->putJson('/api/v1/zenith/plan', $body)->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(TrainingSchedule::query()->count())->toBe(0);
})->with([
    [[], 'weeks_count'],
    [['weeks_count' => 0, 'weeks' => []], 'weeks_count'],
    [['weeks_count' => 13, 'weeks' => []], 'weeks_count'],
    [['weeks_count' => '1', 'weeks' => [(object) []]], 'weeks_count'],
    [['weeks_count' => 1, 'weeks' => []], 'weeks'],
    [['weeks_count' => 2, 'weeks' => [(object) []]], 'weeks'],
    [['weeks_count' => 1, 'weeks' => (object) ['0' => (object) []]], 'weeks'],
    [['weeks_count' => 1, 'weeks' => [[]]], 'weeks.0'],
    [['weeks_count' => 1, 'weeks' => [(object) ['7' => null]]], 'weeks.0'],
    [['weeks_count' => 1, 'weeks' => [(object) ['foo' => null]]], 'weeks.0'],
    [['weeks_count' => 1, 'weeks' => [(object) ['01' => null]]], 'weeks.0'],
    [['weeks_count' => 1, 'weeks' => [(object) ['1' => 'bad-id']]], 'weeks.0.1'],
    [['weeks_count' => 1, 'weeks' => [(object) []], 'manual_active_week' => 1], 'manual_active_week'],
    [['weeks_count' => 1, 'weeks' => [(object) []], 'manual_active_week' => -1], 'manual_active_week'],
    [['weeks_count' => 1, 'weeks' => [(object) []], 'manual_active_week' => '0'], 'manual_active_week'],
    [['weeks_count' => 1, 'weeks' => [(object) []], 'start_date' => '2026-02-30'], 'start_date'],
]);

it('uses configured week bounds and validates day query dates', function () {
    config(['zenith.max_schedule_weeks' => 1]);
    loginZenith($this, zenithUser());
    $this->putJson('/api/v1/zenith/plan', planDocument())->assertUnprocessable()->assertJsonValidationErrors('weeks_count');
    $this->getJson('/api/v1/zenith/plan/day?date=bad')->assertUnprocessable()->assertJsonValidationErrors('date');
});

it('reads active rotation and counts completed force on local_date rather than creation date', function () {
    $user = zenithUser();
    $routine = fixtureZenithRoutine($user);
    app(SavePlan::class)->execute($user, planDocument($routine->id));
    fixtureWorkout($user);
    loginZenith($this, $user);
    $this->getJson('/api/v1/zenith/plan/day?date=2026-10-12')->assertOk()->assertJsonPath('data.completed', true)
        ->assertJsonPath('data.day_of_week', 1)->assertJsonPath('data.routine.id', $routine->id);
    $this->getJson('/api/v1/zenith/plan/day?date=2026-10-19')->assertJsonPath('data.active_week_index', 1)->assertJsonPath('data.routine', null);
    $this->postJson('/api/v1/zenith/workouts/cardio', ['activity_type' => 'running', 'started_at' => '2026-10-13T10:00:00Z', 'duration_seconds' => 1800])->assertCreated();
    $this->getJson('/api/v1/zenith/plan/day?date=2026-10-13')->assertJsonPath('data.completed', false);
    $this->getJson('/api/v1/zenith/plan/day')->assertJsonPath('data.date', '2026-10-14')->assertJsonPath('data.day_of_week', 3);
});

it('creates, reads, replaces, applies and saves templates with a stable independent copy', function () {
    $user = zenithUser();
    $routine = fixtureZenithRoutine($user);
    loginZenith($this, $user);
    $body = planDocument($routine->id) + ['name' => ' Z plantilla '];
    $template = $this->postJson('/api/v1/zenith/plan-templates', $body)->assertCreated()->assertJsonPath('data.name', 'Z plantilla')
        ->assertJsonPath('data.assigned_days_count', 4)->json('data');
    expect($this->getJson('/api/v1/zenith/plan-templates/'.$template['id'])->assertOk()->json('data'))->toEqual($template);
    $this->postJson('/api/v1/zenith/plan-templates/'.$template['id'].'/apply')->assertOk()->assertJsonPath('data.start_date', '2026-10-14')
        ->assertJsonPath('data.manual_active_week', null)->assertJsonPath('data.weeks.1.0.id', $routine->id);
    $this->postJson('/api/v1/zenith/plan-templates/'.$template['id'].'/apply', ['start_date' => '2025-12-31'])->assertJsonPath('data.start_date', '2025-12-31');
    $saved = $this->postJson('/api/v1/zenith/plan/save-as-template', ['name' => 'A copia'])->assertCreated()->assertJsonPath('data.assigned_days_count', 4)->json('data');
    $this->putJson('/api/v1/zenith/plan-templates/'.$template['id'], ['name' => 'Z nueva', 'weeks_count' => 1, 'weeks' => [(object) []]])
        ->assertOk()->assertJsonPath('data.weeks_count', 1)->assertJsonPath('data.assigned_days_count', 0);
    $this->getJson('/api/v1/zenith/plan')->assertJsonPath('data.weeks_count', 2)->assertJsonPath('data.weeks.0.1.id', $routine->id);
    $this->getJson('/api/v1/zenith/plan-templates')->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $saved['id'])->assertJsonMissingPath('data.0.weeks');
    $this->deleteJson('/api/v1/zenith/plan-templates/'.$template['id'])->assertNoContent();
    $this->getJson('/api/v1/zenith/plan-templates/'.$template['id'])->assertNotFound();
    expect(TrainingSchedule::withTrashed()->find($template['id'])->trashed())->toBeTrue();
});

it('enforces the template limit for both creation paths and frees it on logical deletion', function () {
    config(['zenith.max_schedule_templates' => 1]);
    loginZenith($this, zenithUser());
    $template = $this->postJson('/api/v1/zenith/plan/save-as-template', ['name' => 'Vacía'])->assertCreated()->assertJsonPath('data.weeks_count', 1)->json('data.id');
    expect(TrainingSchedule::query()->where('kind', 'active')->exists())->toBeFalse();
    $this->postJson('/api/v1/zenith/plan-templates', planDocument() + ['name' => 'Otra'])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson('/api/v1/zenith/plan/save-as-template', ['name' => 'Otra'])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->deleteJson('/api/v1/zenith/plan-templates/'.$template)->assertNoContent();
    $this->postJson('/api/v1/zenith/plan-templates', planDocument() + ['name' => 'Otra'])->assertCreated();
});

it('validates template names, documents and apply dates', function () {
    loginZenith($this, zenithUser());
    $this->postJson('/api/v1/zenith/plan-templates', planDocument() + ['name' => '  '])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson('/api/v1/zenith/plan/save-as-template', ['name' => str_repeat('a', 161)])->assertUnprocessable()->assertJsonValidationErrors('name');
    $id = $this->postJson('/api/v1/zenith/plan-templates', planDocument() + ['name' => 'Bien'])->assertCreated()->json('data.id');
    $this->putJson('/api/v1/zenith/plan-templates/'.$id, ['name' => 'Incompleta'])->assertUnprocessable()->assertJsonValidationErrors('weeks_count');
    $this->postJson('/api/v1/zenith/plan-templates/'.$id.'/apply', ['start_date' => 'bad'])->assertUnprocessable()->assertJsonValidationErrors('start_date');
});

it('rechaza fechas anteriores a 1900 sin error del servidor', function () {
    $user = zenithUser();
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/plan', ['weeks_count' => 1, 'weeks' => [[]], 'start_date' => '0000-01-01'])->assertUnprocessable()->assertJsonValidationErrors('start_date');
    $this->getJson('/api/v1/zenith/plan/day?date=0000-01-01')->assertUnprocessable()->assertJsonValidationErrors('date');
    $this->getJson('/api/v1/zenith/streak-protections?from=0000-01-01')->assertUnprocessable()->assertJsonValidationErrors('from');
    $this->deleteJson('/api/v1/zenith/streak-protections/0000-01-01')->assertUnprocessable();
});
