<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Zenith\Compliance\Actions\EvaluateWeek;
use Zenith\Compliance\Models\WeeklyCompliance;

require_once __DIR__.'/ComplianceFixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-20T12:00:00Z'));
});

it('evalúa y devuelve ocho semanas propias por defecto y admite un rango acotado', function () {
    $user = zenithUser();
    complianceGoal($user, 4);
    loginZenith($this, $user);
    $this->getJson('/api/v1/zenith/compliance/weeks')->assertOk()->assertJsonCount(8, 'data')
        ->assertJsonPath('data.0.week_start', '2026-10-19')->assertJsonPath('data.7.week_start', '2026-08-31')
        ->assertJsonStructure(['data' => [['week_start', 'goal', 'protected_days', 'effective_target', 'training_days', 'shortfall', 'status', 'evaluated_at']]]);
    $this->getJson('/api/v1/zenith/compliance/weeks?weeks=2')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.1.week_start', '2026-10-12');
    expect(WeeklyCompliance::query()->where('user_id', $user->id)->count())->toBe(8);
});

it('un administrador solo obtiene su cuenta aunque envíe el identificador de otra', function () {
    $a = zenithUser(['role' => 'admin']);
    $b = zenithUser();
    complianceGoal($a, 1);
    complianceGoal($b, 4);
    complianceWorkout($a, '2026-10-12');
    $other = app(EvaluateWeek::class)->execute($b->id, '2026-10-12');
    $otherBefore = $other->fresh()->getAttributes();
    loginZenith($this, $a);
    $this->getJson('/api/v1/zenith/compliance/weeks?weeks=2&user_id='.$b->id)->assertOk()
        ->assertJsonPath('data.1.goal', 1)->assertJsonPath('data.1.shortfall', 0)->assertJsonPath('data.1.training_days', 1)
        ->assertJsonMissingPath('data.1.user_id');
    expect($other->fresh()->getAttributes())->toEqual($otherBefore)
        ->and(WeeklyCompliance::query()->where('user_id', $b->id)->count())->toBe(1);
});

it('exige sesión y acceso a Zenith antes de evaluar', function () {
    $this->getJson('/api/v1/zenith/compliance/weeks')->assertUnauthorized();
    loginZenith($this, userWithoutZenith(['role' => 'admin']));
    $this->getJson('/api/v1/zenith/compliance/weeks')->assertForbidden();
    expect(WeeklyCompliance::query()->count())->toBe(0);
});

it('rechaza cantidades de semanas no válidas', function (string $query) {
    loginZenith($this, zenithUser());
    $this->getJson('/api/v1/zenith/compliance/weeks?'.$query)->assertUnprocessable()->assertJsonValidationErrors('weeks');
    expect(WeeklyCompliance::query()->count())->toBe(0);
})->with(['weeks=0', 'weeks=-1', 'weeks=105', 'weeks=1.5', 'weeks=texto', 'weeks[]=2']);
