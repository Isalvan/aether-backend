<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Events\Models\OutboxMessage;
use Zenith\Compliance\Actions\EvaluateWeek;
use Zenith\Compliance\Models\WeeklyCompliance;
use Zenith\Compliance\Models\WeeklyTarget;
use Zenith\Workouts\Models\Workout;

require_once __DIR__.'/ComplianceFixtures.php';
require_once __DIR__.'/ImportFixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-20T12:00:00Z'));
});

afterEach(function () {
    cleanupZenithImportFiles($this);
});

it('resuelve historia importada sin límite temporal y reevalúa correcciones y poda', function () {
    $user = zenithUser();
    $evaluate = app(EvaluateWeek::class);
    $evaluate->execute($user->id, '2020-01-06');
    $evaluate->execute($user->id, '2020-01-13');
    $export = emptyZenithImportExport();
    $export['collections']['workouts'] = [['id' => 'cardio-historico', 'name' => 'Cardio sintético histórico', 'date' => '2020-01-06', 'sessionType' => 'cardio',
        'cardioStats' => ['type' => 'CORRER', 'duration' => 30]]];
    runZenithImport($this, $user, $export);
    expect(WeeklyCompliance::query()->where('week_start', '2020-01-06')->sole()->shortfall)->toBe(3);
    $events = OutboxMessage::query()->count();
    runZenithImport($this, $user, $export);
    expect(OutboxMessage::query()->count())->toBe($events);
    $export['collections']['workouts'][0]['date'] = '2020-01-13';
    runZenithImport($this, $user, $export);
    expect(WeeklyCompliance::query()->where('week_start', '2020-01-06')->sole()->shortfall)->toBe(4)
        ->and(WeeklyCompliance::query()->where('week_start', '2020-01-13')->sole()->shortfall)->toBe(3);
    runZenithImport($this, $user, emptyZenithImportExport(), ['--prune' => true]);
    expect(WeeklyCompliance::query()->where('week_start', '2020-01-13')->sole()->shortfall)->toBe(4)
        ->and(OutboxMessage::query()->where('event_name', 'zenith.compliance.shortfall_resolved')->count())->toBe(2);
});

it('resuelve con justificantes importados y vuelve a declarar con su poda', function () {
    $user = zenithUser();
    complianceGoal($user, 1);
    app(EvaluateWeek::class)->execute($user->id, '2020-01-06');
    $export = emptyZenithImportExport();
    $export['collections']['streak_protections'] = [['id' => '2020-01-06', 'reason' => 'sick']];
    runZenithImport($this, $user, $export);
    expect(WeeklyCompliance::query()->sole()->shortfall)->toBe(0);
    runZenithImport($this, $user, emptyZenithImportExport(), ['--prune' => true]);
    expect(WeeklyCompliance::query()->sole()->shortfall)->toBe(1)
        ->and(OutboxMessage::query()->where('event_name', 'zenith.compliance.shortfall_resolved')->count())->toBe(1);
});

it('una simulación de importación revierte objetivos estados eventos y entrenamientos', function () {
    $user = zenithUser();
    $export = emptyZenithImportExport();
    $export['collections']['user_settings'] = ['id' => 'synthetic-owner', 'weeklyTarget' => 1];
    $export['collections']['workouts'] = [['id' => 'cardio-simulado', 'name' => 'Cardio sintético', 'date' => '2020-01-06', 'sessionType' => 'cardio',
        'cardioStats' => ['type' => 'CORRER', 'duration' => 30]]];
    runZenithImport($this, $user, $export, ['--dry-run' => true]);
    expect(WeeklyTarget::query()->count())->toBe(0)->and(WeeklyCompliance::query()->count())->toBe(0)
        ->and(Workout::query()->count())->toBe(0)->and(OutboxMessage::query()->count())->toBe(0);
});
