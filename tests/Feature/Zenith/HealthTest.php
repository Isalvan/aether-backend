<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Zenith\Health\Actions\PutHealthDays;
use Zenith\Health\Models\HealthDay;

require_once __DIR__.'/Fixtures.php';
require_once __DIR__.'/ImportFixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-08T12:00:00Z'));
});

afterEach(function () {
    cleanupZenithImportFiles($this);
});

/** @return array<string, mixed> */
function healthDayInput(array $overrides = []): array
{
    return [
        'date' => '2026-12-07', 'steps' => 9123, 'distance_km' => 6.54, 'active_kcal' => 420,
        'heart_rate' => ['avg' => 72, 'min' => 48, 'max' => 160], 'resting_heart_rate' => 52, 'hrv_ms' => 41,
        'spo2' => ['avg' => 96.4, 'min' => 91], 'respiratory_rate' => 14.2, 'vo2max' => 44.1,
        'sleep' => ['minutes' => 440, 'in_bed_minutes' => 480, 'deep_minutes' => 90, 'rem_minutes' => 110, 'light_minutes' => 240,
            'awake_minutes' => 40, 'start' => '2026-12-06T23:30:00+01:00', 'end' => '2026-12-07T07:30:00+01:00'],
        ...$overrides,
    ];
}

it('saves several days, returns the contract and lists them newest first', function () {
    $user = zenithUser();
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/health/days', ['days' => [healthDayInput(), ['date' => '2026-12-08', 'steps' => 1200]]])
        ->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.date', '2026-12-07')
        ->assertJsonPath('data.0.heart_rate', ['avg' => 72, 'min' => 48, 'max' => 160])
        ->assertJsonPath('data.0.spo2.avg', 96.4)
        ->assertJsonPath('data.0.sleep.start', '2026-12-06T22:30:00.000000Z')
        ->assertJsonPath('data.0.sleep.deep_minutes', 90)
        ->assertJsonPath('data.0.source', 'health_connect')
        ->assertJsonPath('data.1.heart_rate', ['avg' => null, 'min' => null, 'max' => null]);
    $this->getJson('/api/v1/zenith/health/days')->assertOk()
        ->assertJsonPath('data.0.date', '2026-12-08')->assertJsonPath('data.1.date', '2026-12-07')
        ->assertJsonPath('meta.per_page', 90);
    $this->getJson('/api/v1/zenith/health/days?from=2026-12-08')->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/zenith/health/days?to=2026-12-07')->assertJsonCount(1, 'data');
});

it('merges like Firestore: missing fields are kept and null clears them', function () {
    $user = zenithUser();
    loginZenith($this, $user);
    $id = $this->putJson('/api/v1/zenith/health/days', ['days' => [healthDayInput()]])->json('data.0.id');
    $this->putJson('/api/v1/zenith/health/days', ['days' => [['date' => '2026-12-07', 'steps' => 10000, 'heart_rate' => ['max' => 170]]]])
        ->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.steps', 10000)
        ->assertJsonPath('data.0.heart_rate', ['avg' => 72, 'min' => 48, 'max' => 170])
        ->assertJsonPath('data.0.sleep.minutes', 440);
    $this->putJson('/api/v1/zenith/health/days', ['days' => [['date' => '2026-12-07', 'sleep' => null, 'vo2max' => null]]])
        ->assertOk()->assertJsonPath('data.0.sleep.minutes', null)->assertJsonPath('data.0.sleep.start', null)
        ->assertJsonPath('data.0.vo2max', null)->assertJsonPath('data.0.steps', 10000);
    expect(HealthDay::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('rejects impossible values, unknown keys, repeated and future days', function (array $days, string $error) {
    loginZenith($this, zenithUser());
    $this->putJson('/api/v1/zenith/health/days', ['days' => $days])->assertUnprocessable()->assertJsonValidationErrors($error);
})->with([
    'pasos negativos' => [[healthDayInput(['steps' => -1])], 'days.0.steps'],
    'pasos con decimales' => [[healthDayInput(['steps' => 10.5])], 'days.0.steps'],
    'oxígeno imposible' => [[healthDayInput(['spo2' => ['avg' => 120]])], 'days.0.spo2.avg'],
    'clave desconocida' => [[healthDayInput(['is_admin' => true])], 'days.0'],
    'clave anidada desconocida' => [[healthDayInput(['heart_rate' => ['avg' => 70, 'extra' => 1]])], 'days.0.heart_rate'],
    'sueño imposible' => [[healthDayInput(['sleep' => ['minutes' => 3000]])], 'days.0.sleep.minutes'],
    'instante sin zona' => [[healthDayInput(['sleep' => ['start' => '2026-12-06T23:30:00']])], 'days.0.sleep.start'],
    'día repetido' => [[healthDayInput(), healthDayInput()], 'days.0.date'],
    'pasado mañana' => [[healthDayInput(['date' => '2026-12-10'])], 'days.0.date'],
    'fecha mal escrita' => [[healthDayInput(['date' => '07/12/2026'])], 'days.0.date'],
    'sin días' => [[], 'days'],
]);

it('accepts tomorrow because the watch can be ahead of the account timezone', function () {
    loginZenith($this, zenithUser());
    $this->putJson('/api/v1/zenith/health/days', ['days' => [['date' => '2026-12-09', 'steps' => 10]]])->assertOk();
});

it('keeps each account separate and deletes a day', function () {
    $owner = zenithUser();
    $other = zenithUser();
    app(PutHealthDays::class)->execute($owner, [healthDayInput()]);
    loginZenith($this, $other);
    $this->getJson('/api/v1/zenith/health/days')->assertOk()->assertJsonCount(0, 'data');
    $this->deleteJson('/api/v1/zenith/health/days/2026-12-07')->assertNotFound();
    loginZenith($this, $owner);
    $this->deleteJson('/api/v1/zenith/health/days/2026-12-07')->assertNoContent();
    $this->deleteJson('/api/v1/zenith/health/days/no-es-fecha')->assertUnprocessable();
    expect(HealthDay::query()->count())->toBe(0);
});

it('needs a session with Zenith', function () {
    $this->getJson('/api/v1/zenith/health/days')->assertUnauthorized();
});

it('imports the optional health_days collection from Firestore, dropping only out of range metrics', function () {
    $user = zenithUser();
    $export = emptyZenithImportExport();
    $export['collections']['health_days'] = [
        ['id' => '2026-12-07', 'date' => '2026-12-07', 'steps' => 9123, 'distanceKm' => 6.54, 'heartRate' => ['avg' => 72, 'min' => 48, 'max' => 300],
            'restingHr' => 52, 'spo2' => ['avg' => 96.4, 'min' => 91], 'sleep' => ['minutes' => 440, 'inBedMinutes' => 480, 'deep' => 90,
                'start' => '2026-12-06T22:30:00.000Z', 'end' => '2026-12-07T06:30:00.000Z'], 'source' => 'health_connect'],
        ['id' => 'no-es-un-dia', 'steps' => 10],
    ];
    // El día no válido se omite, así que el comando termina con 2 (completado con omisiones).
    $report = runZenithImport($this, $user, $export, [], 2);
    $day = HealthDay::query()->where('user_id', $user->id)->sole();
    expect($day->steps)->toBe(9123)->and($day->heart_rate_max)->toBeNull()->and($day->heart_rate_avg)->toBe(72)
        ->and($day->spo2_avg)->toBe(96.4)->and($day->sleep_deep_minutes)->toBe(90)->and($day->source)->toBe('import')
        ->and($report['issues']['health_days: día no válido']['count'])->toBe(1);
    // Repetible: volver a importar no duplica.
    runZenithImport($this, $user, $export, [], 2);
    expect(HealthDay::query()->where('user_id', $user->id)->count())->toBe(1);
});
