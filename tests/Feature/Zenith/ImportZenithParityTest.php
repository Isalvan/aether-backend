<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Zenith\Planning\Models\PlanVersion;
use Zenith\Planning\Models\TrainingSchedule;
use Zenith\Push\Models\PushSubscription;
use Zenith\Routines\Models\Routine;
use Zenith\Streak\Models\StreakProtection;
use Zenith\Workouts\Models\Workout;

require_once __DIR__.'/ImportFixtures.php';
require_once __DIR__.'/Fixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    // Jueves 15 de octubre de 2026.
    $this->travelTo(CarbonImmutable::parse('2026-10-15T12:00:00Z'));
});

afterEach(function () {
    cleanupZenithImportFiles($this);
});

it('imports the firestore id as client_id, the routine of origin and its name', function () {
    $user = zenithUser();
    $export = zenithImportExport(false);
    $export['collections']['workouts'][0] += ['routineId' => 'routine-source', 'routineName' => ' Rutina del día '];
    runZenithImport($this, $user, $export, ['--weight-unit' => 'kg']);
    $workout = Workout::query()->where('session_type', 'strength')->sole();
    expect($workout->client_id)->toBe('strength-source')->and($workout->routine_name)->toBe('Rutina del día')
        ->and($workout->routine_id)->toBe(Routine::query()->sole()->id)
        ->and(Workout::query()->where('session_type', 'cardio')->sole()->client_id)->toBe('cardio-source');
    // Retrying the same workout from the app does not duplicate it.
    loginZenith($this, $user);
    $this->postJson('/api/v1/zenith/workouts/cardio', ['activity_type' => 'running', 'started_at' => '2026-10-13T21:30:00Z', 'duration_seconds' => 2700, 'client_id' => 'cardio-source'])
        ->assertOk()->assertJsonPath('data.id', Workout::query()->where('session_type', 'cardio')->sole()->id);
});

it('imports injury protections with their zone', function () {
    $user = zenithUser();
    $export = zenithImportExport(false);
    $export['collections']['streak_protections'] = [['id' => '2026-10-11', 'reason' => 'injury', 'zone' => ' Rodilla ', 'notes' => 'Fisio'],
        ['id' => '2026-10-10', 'reason' => 'sick', 'zone' => 'Ignorada']];
    runZenithImport($this, $user, $export, ['--weight-unit' => 'kg']);
    $injury = StreakProtection::query()->where('protected_date', '2026-10-11')->sole();
    expect($injury->reason)->toBe('injury')->and($injury->zone)->toBe('Rodilla')
        ->and(StreakProtection::query()->where('protected_date', '2026-10-10')->sole()->zone)->toBeNull();
});

it('imports deload weeks, a future pending plan and the plan history', function () {
    $user = zenithUser();
    $export = zenithImportExport(false);
    $export['collections']['weekly_plan']['weeks']['1']['deload'] = true;
    $export['collections']['weekly_plan']['pendingPlan'] = ['effectiveFrom' => '2026-10-19', 'plan' => ['weeksCount' => 1, 'startDate' => '2026-10-19',
        'manualActiveWeek' => null, 'weeks' => ['0' => ['2' => 'routine-source', 'deload' => true]]]];
    $export['collections']['weekly_templates'][0]['weeks']['0']['deload'] = true;
    $export['collections']['weekly_plan_versions'] = [
        ['id' => '1970-01-05', 'weeksCount' => 1, 'startDate' => '1970-01-05', 'manualActiveWeek' => null, 'weeks' => ['0' => ['1' => 'deleted-routine']]],
        ['id' => '2026-10-12', 'weeksCount' => 2, 'startDate' => '2026-10-12', 'manualActiveWeek' => 1, 'weeks' => ['0' => ['1' => 'routine-source'], '1' => ['deload' => true]]],
        ['id' => '2026-10-19', 'weeksCount' => 1, 'startDate' => '2026-10-19', 'manualActiveWeek' => null, 'weeks' => ['0' => ['2' => 'routine-source', 'deload' => true]]],
    ];
    $report = runZenithImport($this, $user, $export, ['--weight-unit' => 'kg']);
    expect($report['issues'])->not->toHaveKey('día de plan inválido');
    $routine = Routine::query()->sole();
    $active = TrainingSchedule::query()->where('kind', 'active')->sole();
    $pending = TrainingSchedule::query()->where('kind', 'pending')->sole();
    expect($active->deload_weeks)->toBe([1])->and($pending->effective_from->toDateString())->toBe('2026-10-19')
        ->and($pending->deload_weeks)->toBe([0])->and($pending->routineWeeks()[0][2])->toBe($routine->id)
        ->and(TrainingSchedule::query()->where('kind', 'template')->sole()->deload_weeks)->toBe([0]);
    $versions = PlanVersion::query()->orderBy('effective_from')->get();
    expect($versions)->toHaveCount(3)->and($versions[0]->document['weeks'][0][1])->toBe('deleted-routine')
        ->and($versions[1]->document['weeks'][0][1])->toBe($routine->id)->and($versions[1]->document['deload_weeks'])->toBe([1])
        ->and($versions[1]->document['manual_active_week'])->toBe(1);

    // Re-importing without the pending plan removes it; versions are replaced, not duplicated.
    unset($export['collections']['weekly_plan']['pendingPlan']);
    runZenithImport($this, $user, $export, ['--weight-unit' => 'kg']);
    expect(TrainingSchedule::query()->where('kind', 'pending')->exists())->toBeFalse()->and(PlanVersion::query()->count())->toBe(3);
});

it('imports a pending plan that already arrived as the active plan', function () {
    $user = zenithUser();
    $export = zenithImportExport(false);
    $export['collections']['weekly_plan']['pendingPlan'] = ['effectiveFrom' => '2026-10-12', 'plan' => ['weeksCount' => 1, 'startDate' => '2026-10-12',
        'manualActiveWeek' => null, 'weeks' => ['0' => ['5' => 'routine-source']]]];
    runZenithImport($this, $user, $export, ['--weight-unit' => 'kg']);
    $active = TrainingSchedule::query()->where('kind', 'active')->with('days.routine')->sole();
    expect($active->weeks_count)->toBe(1)->and($active->routineWeeks()[0][5])->toBe(Routine::query()->sole()->id)
        ->and(TrainingSchedule::query()->where('kind', 'pending')->exists())->toBeFalse();
});

it('imports the rest timer push setting and the achievement levels already celebrated', function () {
    $user = zenithUser();
    $export = zenithImportExport(false);
    $export['collections']['user_settings']['restPushEnabled'] = true;
    $export['collections']['achievements_seen'] = ['id' => 'achievements', 'seen' => ['volumen' => 2, 'constancia' => 4.0, 'No válido' => 1, 'cardio' => 0]];
    $report = runZenithImport($this, $user, $export, ['--weight-unit' => 'kg']);
    expect(json_encode($report, JSON_UNESCAPED_UNICODE))->toContain('logro visto no válido');
    loginZenith($this, $user);
    $this->getJson('/api/v1/zenith/settings')->assertJsonPath('data.rest_push_enabled', true);
    $this->getJson('/api/v1/zenith/achievements/seen')->assertExactJson(['data' => ['seen' => ['constancia' => 4, 'volumen' => 2]]]);
    // Importing again never lowers a level the app has already celebrated.
    $this->putJson('/api/v1/zenith/achievements/seen', ['seen' => ['constancia' => 6, 'volumen' => 2]])->assertOk();
    runZenithImport($this, $user, $export, ['--weight-unit' => 'kg']);
    $this->getJson('/api/v1/zenith/achievements/seen')->assertExactJson(['data' => ['seen' => ['constancia' => 6, 'volumen' => 2]]]);
});

it('imports the push devices so they keep working without subscribing again', function () {
    config(['zenith.push.allowed_hosts' => ['push.example.net']]);
    $user = zenithUser();
    $export = zenithImportExport(false);
    $keys = ['p256dh' => 'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4', 'auth' => 'BTBZMqHH6r4Tts7J_aSIgg'];
    $export['collections']['push_devices'] = [
        ['id' => 'device-a', 'endpoint' => 'https://push.example.net/send/a', 'keys' => $keys, 'userAgent' => 'Navegador sintético'],
        ['id' => 'device-b', 'endpoint' => 'http://push.example.net/send/b', 'keys' => $keys],
        ['id' => 'device-c', 'endpoint' => 'https://push.example.net/send/c', 'keys' => ['p256dh' => 'AAAA', 'auth' => $keys['auth']]],
        ['id' => 'device-d', 'endpoint' => 'https://10.0.0.5/send/d', 'keys' => $keys],
    ];
    $report = runZenithImport($this, $user, $export, ['--weight-unit' => 'kg']);
    expect(json_encode($report, JSON_UNESCAPED_UNICODE))->toContain('dispositivo push no válido')->not->toContain('BTBZMqHH6r4Tts7J_aSIgg');
    $device = PushSubscription::query()->sole();
    expect($device->user_id)->toBe($user->id)->and($device->endpoint)->toBe('https://push.example.net/send/a')
        ->and($device->user_agent)->toBe('Navegador sintético')->and($device->auth)->toBe($keys['auth']);
    // Importing again does not duplicate it.
    runZenithImport($this, $user, $export, ['--weight-unit' => 'kg']);
    expect(PushSubscription::query()->count())->toBe(1);
});

it('importa el tema y el título elegidos e ignora el tema antiguo «dark»', function () {
    $user = zenithUser();
    $export = zenithImportExport(false);
    $export['collections']['user_settings']['theme'] = 'neon';
    $export['collections']['user_settings']['title'] = 'Motor Híbrido';
    runZenithImport($this, $user, $export, ['--weight-unit' => 'kg']);
    loginZenith($this, $user);
    $this->getJson('/api/v1/zenith/settings')->assertJsonPath('data.theme', 'neon')->assertJsonPath('data.title', 'Motor Híbrido');

    $other = zenithUser();
    $export['collections']['user_settings']['theme'] = 'dark';
    $report = runZenithImport($this, $other, $export, ['--weight-unit' => 'kg']);
    loginZenith($this, $other);
    expect(json_encode($report, JSON_UNESCAPED_UNICODE))->not->toContain('ajuste inválido: theme');
    $this->getJson('/api/v1/zenith/settings')->assertJsonPath('data.theme', null)->assertJsonPath('data.title', 'Motor Híbrido');
});
