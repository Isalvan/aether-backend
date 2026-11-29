<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Platform\Audit\Models\AuditEntry;
use Zenith\Streak\Actions\PutProtection;
use Zenith\Streak\Models\StreakProtection;

require_once __DIR__.'/Fixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-13T12:00:00Z'));
});

it('creates updates and deletes a protection with stable identity and no audit', function () {
    $user = zenithUser();
    loginZenith($this, $user);
    $audits = AuditEntry::query()->count();
    $id = (string) Str::uuid7();
    $created = $this->putJson('/api/v1/zenith/streak-protections/2026-10-12', ['reason' => 'sick', 'notes' => 'Reposo', 'id' => $id, 'user_id' => zenithUser()->id,
        'created_at' => '1900-01-01', 'updated_at' => '1900-01-01'])->assertCreated()->assertJsonPath('data.date', '2026-10-12')->json('data');
    expect($created['id'])->not->toBe($id);
    $this->putJson('/api/v1/zenith/streak-protections/2026-10-12', ['reason' => 'vacation'])->assertOk()->assertJsonPath('data.notes', 'Reposo');
    $this->putJson('/api/v1/zenith/streak-protections/2026-10-12', ['reason' => 'personal', 'notes' => null])
        ->assertOk()->assertJsonPath('data.id', $created['id'])->assertJsonPath('data.notes', null)->assertJsonPath('data.reason', 'personal');
    $this->putJson('/api/v1/zenith/streak-protections/2026-10-12', ['reason' => 'other'])->assertOk()->assertJsonPath('data.notes', null);
    expect(StreakProtection::query()->sole()->user_id)->toBe($user->id)->and(AuditEntry::query()->count())->toBe($audits);
    $this->getJson('/api/v1/zenith/streak-protections')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $created['id']);
    $this->deleteJson('/api/v1/zenith/streak-protections/2026-10-12')->assertNoContent();
    $this->deleteJson('/api/v1/zenith/streak-protections/2026-10-12')->assertNotFound();
});

it('lists the last ninety inclusive dates by default and validates the four hundred day bound', function () {
    $user = zenithUser();
    foreach (['2026-07-15', '2026-07-16', '2026-10-12', '2026-10-13', '2026-10-14'] as $date) {
        app(PutProtection::class)->execute($user, $date, ['reason' => 'vacation']);
    }
    loginZenith($this, $user);
    $this->getJson('/api/v1/zenith/streak-protections')->assertJsonCount(3, 'data')->assertJsonPath('data.0.date', '2026-10-13')->assertJsonPath('data.2.date', '2026-07-16');
    $this->getJson('/api/v1/zenith/streak-protections?from=2026-10-12&to=2026-10-14')->assertJsonCount(3, 'data')->assertJsonPath('data.0.date', '2026-10-14');
    $this->getJson('/api/v1/zenith/streak-protections?from=2026-10-12')->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/zenith/streak-protections?to=2026-10-14')->assertJsonCount(3, 'data');
    $this->getJson('/api/v1/zenith/streak-protections?from=2025-01-01&to=2026-02-04')->assertOk();
    $this->getJson('/api/v1/zenith/streak-protections?from=2025-01-01&to=2026-02-05')->assertUnprocessable()->assertJsonValidationErrors('to');
    $this->getJson('/api/v1/zenith/streak-protections?from=2026-10-13&to=2026-10-12')->assertUnprocessable()->assertJsonValidationErrors('to');
    $this->getJson('/api/v1/zenith/streak-protections?from=bad')->assertUnprocessable()->assertJsonValidationErrors('from');
});

it('accepts every reason and the exact date boundaries', function (string $reason) {
    loginZenith($this, zenithUser());
    $this->putJson('/api/v1/zenith/streak-protections/1900-01-01', ['reason' => $reason, 'notes' => str_repeat('a', 500)])->assertCreated();
    $this->putJson('/api/v1/zenith/streak-protections/2027-10-14', ['reason' => $reason])->assertCreated();
})->with(['sick', 'injury', 'vacation', 'personal', 'other']);

it('rejects invalid protection dates and bodies', function (string $date, array $body, string $field) {
    loginZenith($this, zenithUser());
    $this->putJson('/api/v1/zenith/streak-protections/'.$date, $body)->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(StreakProtection::query()->count())->toBe(0);
})->with([
    ['1899-12-31', ['reason' => 'sick'], 'date'],
    ['2027-10-15', ['reason' => 'sick'], 'date'],
    ['2026-02-30', ['reason' => 'sick'], 'date'],
    ['bad', ['reason' => 'sick'], 'date'],
    ['2026-10-12', [], 'reason'],
    ['2026-10-12', ['reason' => 'unknown'], 'reason'],
    ['2026-10-12', ['reason' => 'other', 'notes' => str_repeat('a', 501)], 'notes'],
    ['2026-10-12', ['reason' => 'other', 'notes' => []], 'notes'],
    ['2026-10-12', ['reason' => 'sick', 'zone' => 'Rodilla'], 'zone'],
    ['2026-10-12', ['reason' => 'injury', 'zone' => str_repeat('a', 101)], 'zone'],
    ['2026-10-12', ['reason' => 'injury', 'zone' => ['Rodilla']], 'zone'],
]);

it('stores the injury zone and clears it when the reason changes', function () {
    loginZenith($this, zenithUser());
    $this->putJson('/api/v1/zenith/streak-protections/2026-10-12', ['reason' => 'injury', 'zone' => '  Hombro derecho ', 'notes' => 'Fisio'])->assertCreated()
        ->assertJsonPath('data.reason', 'injury')->assertJsonPath('data.zone', 'Hombro derecho');
    $this->putJson('/api/v1/zenith/streak-protections/2026-10-12', ['reason' => 'injury', 'notes' => 'Fisio'])->assertOk()->assertJsonPath('data.zone', 'Hombro derecho');
    $this->putJson('/api/v1/zenith/streak-protections/2026-10-12', ['reason' => 'injury', 'zone' => null])->assertOk()->assertJsonPath('data.zone', null);
    $this->putJson('/api/v1/zenith/streak-protections/2026-10-12', ['reason' => 'injury', 'zone' => 'Rodilla'])->assertOk()->assertJsonPath('data.zone', 'Rodilla');
    $this->putJson('/api/v1/zenith/streak-protections/2026-10-12', ['reason' => 'sick'])->assertOk()->assertJsonPath('data.zone', null);
    $this->getJson('/api/v1/zenith/streak-protections?from=2026-10-01&to=2026-10-13')->assertJsonPath('data.0.zone', null)->assertJsonPath('data.0.reason', 'sick');
});
