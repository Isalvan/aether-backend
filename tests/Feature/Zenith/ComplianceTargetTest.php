<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Accounts\Models\UserPreference;
use Zenith\Compliance\Actions\EvaluateWeek;
use Zenith\Compliance\Actions\SnapshotWeeklyTarget;
use Zenith\Compliance\Models\WeeklyTarget;
use Zenith\Settings\Actions\UpdateSettings;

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
    $evaluate = app(EvaluateWeek::class);
    expect($evaluate->execute($user->id, '2026-10-12')->goal)->toBe(4);
    $this->travelTo(CarbonImmutable::parse('2026-10-14T12:00:00Z'));
    app(UpdateSettings::class)->execute($user, ['weekly_workout_goal' => $nextGoal]);
    expect($evaluate->execute($user->id, '2026-10-12')->goal)->toBe(4);
    $this->travelTo(CarbonImmutable::parse('2026-10-19 00:00:00', 'Europe/Madrid'));
    expect($evaluate->execute($user->id, '2026-10-19')->goal)->toBe($nextGoal)
        ->and(WeeklyTarget::query()->where('user_id', $user->id)->count())->toBe(2);
})->with([1, 7]);

it('conserva el objetivo vigente antes del primer cambio HTTP aunque aún no hubiera evaluación', function (int $nextGoal) {
    $this->travelTo(CarbonImmutable::parse('2026-10-14T12:00:00Z'));
    $user = zenithUser();
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/settings', ['weekly_workout_goal' => $nextGoal])->assertOk()->assertJsonPath('data.weekly_workout_goal', $nextGoal);
    $this->putJson('/api/v1/zenith/settings', ['weekly_workout_goal' => 3])->assertOk();
    expect(WeeklyTarget::query()->sole()->goal)->toBe(4)
        ->and(WeeklyTarget::query()->sole()->week_start->toDateString())->toBe('2026-10-12');
    $this->travelTo(CarbonImmutable::parse('2026-10-19T12:00:00Z'));
    expect(app(EvaluateWeek::class)->execute($user->id, '2026-10-19')->goal)->toBe(3);
})->with([1, 7]);

it('conserva también el objetivo anterior cuando lo cambia el importador', function (int $nextGoal) {
    $this->travelTo(CarbonImmutable::parse('2026-10-15T12:00:00Z'));
    $user = zenithUser();
    $export = emptyZenithImportExport();
    $export['collections']['user_settings'] = ['id' => 'synthetic-owner', 'weeklyTarget' => $nextGoal];
    runZenithImport($this, $user, $export);
    expect(app(EvaluateWeek::class)->execute($user->id, '2026-10-12')->goal)->toBe(4);
    $this->travelTo(CarbonImmutable::parse('2026-10-19T12:00:00Z'));
    expect(app(EvaluateWeek::class)->execute($user->id, '2026-10-19')->goal)->toBe($nextGoal);
})->with([1, 7]);

it('ancla la instantánea al lunes local aunque todavía sea domingo en UTC', function () {
    $user = zenithUser();
    UserPreference::query()->create(['user_id' => $user->id, 'timezone' => 'Pacific/Auckland', 'locale' => 'es-ES', 'theme' => 'system']);
    $this->travelTo(CarbonImmutable::parse('2026-10-11T11:00:00Z'));
    app(UpdateSettings::class)->execute($user, ['weekly_workout_goal' => 7]);
    expect(WeeklyTarget::query()->sole()->week_start->toDateString())->toBe('2026-10-12')
        ->and(WeeklyTarget::query()->sole()->goal)->toBe(4);
});

it('no fija objetivos futuros y usa el vigente al evaluar historia sin instantánea', function () {
    $user = zenithUser();
    complianceGoal($user, 3);
    expect(app(SnapshotWeeklyTarget::class)->execute($user->id, '2020-01-01')->goal)->toBe(3);
    expect(fn () => app(SnapshotWeeklyTarget::class)->execute($user->id, '2026-10-19'))->toThrow(InvalidArgumentException::class);
    expect(WeeklyTarget::query()->count())->toBe(1);
});
