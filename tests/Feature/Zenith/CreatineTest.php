<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Zenith\Creatine\Models\CreatineIntake;

require_once __DIR__.'/Fixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-26T12:00:00Z'));
});

it('ZENITH-CREATINA-5 guarda en la cuenta los días que la toma, sin duplicar al reenviar', function () {
    loginZenith($this, zenithUser());
    $this->putJson('/api/v1/zenith/creatine/2026-12-25', ['time' => '21:05'])->assertOk()
        ->assertJsonPath('data.date', '2026-12-25')->assertJsonPath('data.time', '21:05');
    $this->putJson('/api/v1/zenith/creatine/2026-12-25')->assertOk()->assertJsonPath('data.time', '21:05');
    $this->putJson('/api/v1/zenith/creatine/2026-12-26', ['time' => null])->assertOk();
    $this->getJson('/api/v1/zenith/creatine')->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.date', '2026-12-26')->assertJsonPath('data.1.time', '21:05')
        ->assertJsonPath('meta.last_page', 1);
});

it('ZENITH-CREATINA-5 un día desmarcado deja de contar como tomado, aunque se reenvíe', function () {
    loginZenith($this, zenithUser());
    $this->putJson('/api/v1/zenith/creatine/2026-12-26')->assertOk();
    $this->deleteJson('/api/v1/zenith/creatine/2026-12-26')->assertNoContent();
    $this->deleteJson('/api/v1/zenith/creatine/2026-12-26')->assertNoContent();
    $this->getJson('/api/v1/zenith/creatine')->assertOk()->assertJsonCount(0, 'data');
});

it('no admite fechas imposibles ni futuras, y cada cuenta solo ve lo suyo', function () {
    loginZenith($this, zenithUser());
    $this->putJson('/api/v1/zenith/creatine/2026-02-30')->assertUnprocessable();
    $this->putJson('/api/v1/zenith/creatine/2026-12-29')->assertUnprocessable();
    $this->putJson('/api/v1/zenith/creatine/2026-12-26', ['time' => '25:00'])->assertUnprocessable();
    $this->putJson('/api/v1/zenith/creatine/2026-12-26')->assertOk();

    loginZenith($this, zenithUser());
    $this->getJson('/api/v1/zenith/creatine')->assertOk()->assertJsonCount(0, 'data');
    $this->deleteJson('/api/v1/zenith/creatine/2026-12-26')->assertNoContent();
    expect(CreatineIntake::query()->count())->toBe(1);
});

it('ZENITH-CREATINA-2 guarda las dos horas y los periodos del recordatorio en los ajustes', function () {
    loginZenith($this, zenithUser());
    $this->getJson('/api/v1/zenith/settings')->assertOk()
        ->assertJsonPath('data.creatine_enabled', false)->assertJsonPath('data.creatine_last_time', null);
    $periods = [['from' => '2026-12-01', 'to' => '2026-12-10'], ['from' => '2026-12-26', 'to' => null]];
    $this->putJson('/api/v1/zenith/settings', [
        'creatine_enabled' => true, 'creatine_time' => '10:00', 'creatine_last_time' => '23:00', 'creatine_periods' => $periods,
    ])->assertOk()->assertJsonPath('data.creatine_time', '10:00')->assertJsonPath('data.creatine_last_time', '23:00');
    // Una app que aún no sabe de la creatina guarda lo suyo sin borrarla.
    $this->putJson('/api/v1/zenith/settings', ['weight_unit' => 'lb'])->assertOk()
        ->assertJsonPath('data.creatine_enabled', true)->assertJsonPath('data.creatine_periods.1.from', '2026-12-26')->assertJsonCount(2, 'data.creatine_periods');
    $this->putJson('/api/v1/zenith/settings', ['creatine_periods' => [['from' => 'ayer']]])->assertUnprocessable();
});
