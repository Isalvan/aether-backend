<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Platform\Accounts\Models\UserPreference;
use Platform\Audit\Models\AuditEntry;
use Zenith\BodyWeight\Actions\PutBodyWeight;
use Zenith\BodyWeight\Models\BodyWeightEntry;

require_once __DIR__.'/Fixtures.php';

uses(RefreshDatabase::class);

it('creates and updates a day with a stable id, JSON kilograms, UTC instants and no audit', function () {
    $user = zenithUser();
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/settings', ['weight_unit' => 'lb'])->assertOk();
    $resource = $this->putJson('/api/v1/zenith/body-weight/2026-01-01', [
        'weight_kg' => 72.25, 'note' => 'Nota', 'measured_at' => '2026-01-01T08:30:00+02:00',
    ])->assertCreated()->assertJsonPath('data.weight_kg', 72.25)->assertJsonPath('data.log_date', '2026-01-01')
        ->assertJsonPath('data.measured_at', '2026-01-01T06:30:00.000000Z')->json('data');
    $this->putJson('/api/v1/zenith/body-weight/2026-01-01', ['weight_kg' => 73.5])
        ->assertOk()->assertJsonPath('data.id', $resource['id'])->assertJsonPath('data.weight_kg', 73.5)->assertJsonPath('data.note', 'Nota');
    $this->putJson('/api/v1/zenith/body-weight/2026-01-01', ['weight_kg' => 74, 'note' => null])->assertOk()->assertJsonPath('data.note', null);
    $this->putJson('/api/v1/zenith/body-weight/2026-01-01', ['weight_kg' => 74, 'measured_at' => '2026-01-01T08:30:00.123456+02:00'])
        ->assertOk()->assertJsonPath('data.measured_at', '2026-01-01T06:30:00.000000Z');
    $this->getJson('/api/v1/zenith/body-weight')->assertOk()->assertJsonPath('data.0.measured_at', '2026-01-01T06:30:00.000000Z');
    // Sin hora, como lo manda la app al apuntar un pesaje sin rellenarla: se acepta y borra la hora guardada.
    $this->putJson('/api/v1/zenith/body-weight/2026-01-01', ['weight_kg' => 74, 'measured_at' => null])
        ->assertOk()->assertJsonPath('data.measured_at', null);
    $this->putJson('/api/v1/zenith/body-weight/2026-01-02', ['weight_kg' => 80, 'note' => null, 'measured_at' => null])
        ->assertCreated()->assertJsonPath('data.measured_at', null);
    $this->deleteJson('/api/v1/zenith/body-weight/2026-01-02')->assertNoContent();
    expect(BodyWeightEntry::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and(AuditEntry::query()->where('action', 'like', 'zenith.%')->count())->toBe(0);
    $this->deleteJson('/api/v1/zenith/body-weight/2026-01-01')->assertNoContent();
    $this->deleteJson('/api/v1/zenith/body-weight/2026-01-01')->assertNotFound();
});

it('uses today in the account timezone rather than UTC when checking future dates', function (string $timezone, int $todayStatus) {
    $this->travelTo(CarbonImmutable::parse('2026-10-13T11:30:00Z'));
    $user = zenithUser();
    UserPreference::query()->create(['user_id' => $user->id, 'locale' => 'es-ES', 'timezone' => $timezone, 'theme' => 'system']);
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/body-weight/2026-10-14', ['weight_kg' => 70])->assertStatus($todayStatus);
    $this->putJson('/api/v1/zenith/body-weight/2026-10-15', ['weight_kg' => 70])->assertUnprocessable()->assertJsonValidationErrors('date');
    $this->travelBack();
})->with([['Pacific/Auckland', 201], ['UTC', 422]]);

it('paginates in descending calendar order and applies inclusive date filters', function () {
    $user = zenithUser();
    foreach (['2026-01-01' => 72, '2026-01-02' => 73, '2026-01-03' => 74] as $date => $weight) {
        app(PutBodyWeight::class)->execute($user, $date, ['weight_kg' => $weight]);
    }
    loginZenith($this, $user);
    $this->getJson('/api/v1/zenith/body-weight?per_page=2')->assertOk()->assertJsonPath('data.0.log_date', '2026-01-03')
        ->assertJsonCount(2, 'data')->assertJsonPath('meta', ['current_page' => 1, 'per_page' => 2, 'total' => 3, 'last_page' => 2]);
    $this->getJson('/api/v1/zenith/body-weight?per_page=2&page=2')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.log_date', '2026-01-01');
    $this->getJson('/api/v1/zenith/body-weight?from=2026-01-02&to=2026-01-03')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/zenith/body-weight?from=2026-01-03')->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/zenith/body-weight?to=2026-01-01')->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/zenith/body-weight')->assertJsonPath('meta.per_page', 50);
});

it('summarizes an empty account without creating settings', function () {
    loginZenith($this, zenithUser());
    $this->getJson('/api/v1/zenith/body-weight/summary')->assertOk()->assertExactJson(['data' => [
        'count' => 0, 'latest' => null, 'previous' => null, 'delta_kg' => null,
        'days_since_latest' => null, 'average_7d_kg' => null, 'month_first' => null, 'month_delta_kg' => null,
        'min_kg' => null, 'max_kg' => null, 'target_weight_kg' => null,
    ]]);
});

it('summarizes one entry with null deltas and available aggregates', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-15T12:00:00Z'));
    $user = zenithUser();
    $entry = app(PutBodyWeight::class)->execute($user, '2026-10-13', ['weight_kg' => 72.25]);
    loginZenith($this, $user);
    $this->getJson('/api/v1/zenith/body-weight/summary')->assertOk()->assertJsonPath('data.count', 1)
        ->assertJsonPath('data.latest.id', $entry->id)->assertJsonPath('data.previous', null)->assertJsonPath('data.delta_kg', null)
        ->assertJsonPath('data.days_since_latest', 2)->assertJsonPath('data.average_7d_kg', 72.25)
        ->assertJsonPath('data.month_first.id', $entry->id)->assertJsonPath('data.month_delta_kg', null)
        ->assertJsonPath('data.min_kg', 72.25)->assertJsonPath('data.max_kg', 72.25);
    $this->travelBack();
});

it('uses the last recorded date for calendar windows and rounds averages and differences', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15T11:30:00Z'));
    $user = zenithUser();
    UserPreference::query()->create(['user_id' => $user->id, 'locale' => 'es-ES', 'timezone' => 'Pacific/Auckland', 'theme' => 'system']);
    foreach (['2026-09-30' => 90, '2026-10-01' => 80, '2026-10-05' => 79.99, '2026-10-07' => 78.25, '2026-10-13' => 77.10] as $date => $weight) {
        app(PutBodyWeight::class)->execute($user, $date, ['weight_kg' => $weight]);
    }
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/settings', ['target_weight_kg' => 75])->assertOk();
    $this->getJson('/api/v1/zenith/body-weight/summary')->assertOk()->assertJsonPath('data.count', 5)
        ->assertJsonPath('data.latest.log_date', '2026-10-13')->assertJsonPath('data.previous.log_date', '2026-10-07')
        ->assertJsonPath('data.delta_kg', -1.15)->assertJsonPath('data.days_since_latest', 34)
        ->assertJsonPath('data.average_7d_kg', 77.68)->assertJsonPath('data.month_first.log_date', '2026-10-01')
        ->assertJsonPath('data.month_delta_kg', -2.9)->assertJsonPath('data.min_kg', 77.1)->assertJsonPath('data.max_kg', 90)->assertJsonPath('data.target_weight_kg', 75);
    $this->travelBack();
});

it('changes the month baseline to the month of the latest entry', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-04T12:00:00Z'));
    $user = zenithUser();
    app(PutBodyWeight::class)->execute($user, '2026-10-31', ['weight_kg' => 80]);
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/body-weight/2026-11-01', ['weight_kg' => 79.5])->assertCreated();
    $this->getJson('/api/v1/zenith/body-weight/summary')->assertJsonPath('data.month_first.log_date', '2026-11-01')->assertJsonPath('data.month_delta_kg', null)->assertJsonPath('data.delta_kg', -0.5);
    $this->putJson('/api/v1/zenith/body-weight/2026-11-03', ['weight_kg' => 79])->assertCreated();
    $this->getJson('/api/v1/zenith/body-weight/summary')->assertJsonPath('data.month_first.log_date', '2026-11-01')->assertJsonPath('data.month_delta_kg', -0.5)->assertJsonPath('data.average_7d_kg', 79.5);
    $this->travelBack();
});

it('ignores body weight protected fields on insert and update', function () {
    $user = zenithUser();
    loginZenith($this, $user);
    $id = (string) Str::uuid7();
    $protected = ['id' => $id, 'user_id' => $id, 'owner_user_id' => $id, 'system_key' => 'forged', 'version' => 50,
        'log_date' => '1900-01-01', 'created_at' => '1900-01-01', 'updated_at' => '1900-01-01', 'deleted_at' => '1900-01-01'];
    $entry = $this->putJson('/api/v1/zenith/body-weight/2026-01-01', ['weight_kg' => 72.25, ...$protected])->assertCreated()->assertJsonPath('data.log_date', '2026-01-01')->json('data');
    expect($entry['id'])->not->toBe($id)->and(BodyWeightEntry::query()->findOrFail($entry['id'])->user_id)->toBe($user->id);
    $this->putJson('/api/v1/zenith/body-weight/2026-01-01', ['weight_kg' => 72.5, ...$protected])->assertOk()->assertJsonPath('data.id', $entry['id']);
    expect(BodyWeightEntry::query()->count())->toBe(1);
});

it('rejects invalid body weight data without changing an existing entry', function (array $body, string $field) {
    $user = zenithUser();
    $entry = app(PutBodyWeight::class)->execute($user, '2026-01-01', ['weight_kg' => 70]);
    $before = $entry->fresh()->getAttributes();
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/body-weight/2026-01-01', $body)->assertUnprocessable()->assertJsonValidationErrors($field)->assertJsonStructure(['message', 'errors']);
    expect($entry->fresh()->getAttributes())->toEqual($before);
})->with([
    [[], 'weight_kg'], [['weight_kg' => null], 'weight_kg'], [['weight_kg' => 0], 'weight_kg'],
    [['weight_kg' => -1], 'weight_kg'], [['weight_kg' => 1000.01], 'weight_kg'], [['weight_kg' => 70.001], 'weight_kg'],
    [['weight_kg' => '70.25'], 'weight_kg'], [['weight_kg' => true], 'weight_kg'],
    [['weight_kg' => 70, 'note' => str_repeat('a', 1001)], 'note'],
    [['weight_kg' => 70, 'measured_at' => 'not a date'], 'measured_at'],
    [['weight_kg' => 70, 'measured_at' => '2026-01-01 10:00:00'], 'measured_at'],
    [['weight_kg' => 70, 'measured_at' => '2026-02-30T10:00:00Z'], 'measured_at'],
]);

it('validates day formats, historical boundaries and calendar validity', function (string $date) {
    loginZenith($this, zenithUser());
    $this->putJson('/api/v1/zenith/body-weight/'.$date, ['weight_kg' => 70])->assertUnprocessable()->assertJsonValidationErrors('date');
})->with(['1899-12-31', '2026-02-30', '2026-1-01', 'not-a-date']);

it('validates date filters and pagination', function (string $query, string $field) {
    loginZenith($this, zenithUser());
    $this->getJson('/api/v1/zenith/body-weight?'.$query)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    ['from=2026-01-02&to=2026-01-01', 'to'], ['from=2026-02-30', 'from'], ['to=bad-date', 'to'],
    ['per_page=0', 'per_page'], ['per_page=201', 'per_page'], ['per_page=1.5', 'per_page'], ['page=0', 'page'],
]);

it('accepts physical weight boundaries and the maximum page size', function () {
    loginZenith($this, zenithUser());
    $this->putJson('/api/v1/zenith/body-weight/1900-01-01', ['weight_kg' => 0.01])->assertCreated();
    $this->putJson('/api/v1/zenith/body-weight/1900-01-02', ['weight_kg' => 1000])->assertCreated();
    $this->getJson('/api/v1/zenith/body-weight?per_page=200')->assertOk()->assertJsonPath('meta.per_page', 200);
    $this->deleteJson('/api/v1/zenith/body-weight/2999-01-01')->assertNotFound();
});
