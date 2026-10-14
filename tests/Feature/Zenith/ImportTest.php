<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Platform\Accounts\Models\UserPreference;
use Platform\Audit\Models\AuditEntry;
use Zenith\BodyWeight\Models\BodyWeightEntry;
use Zenith\Exercises\Models\Exercise;
use Zenith\Imports\Models\ImportMapping;
use Zenith\Imports\Models\ImportRun;
use Zenith\PersonalBests\Models\PersonalBestProjection;
use Zenith\Planning\Models\TrainingSchedule;
use Zenith\Routines\Models\Routine;
use Zenith\Settings\Models\UserSettings;
use Zenith\Streak\Models\StreakProtection;
use Zenith\Workouts\Models\Workout;
use Zenith\Workouts\Models\WorkoutSet;

require_once __DIR__.'/ImportFixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-15T12:00:00Z'));
});

afterEach(function () {
    cleanupZenithImportFiles($this);
});

it('imports representative history exactly with snapshots, drops, planning and rebuilt records', function () {
    $user = zenithUser();
    $report = runZenithImport($this, $user, zenithImportExport(), exit: 2);
    $settings = UserSettings::query()->sole();
    expect($settings->payload())->toMatchArray(['weight_unit' => 'kg', 'effort_scale' => 'rir', 'weekly_workout_goal' => 1,
        'height_cm' => 175.0, 'target_weight_kg' => 75.0, 'available_days' => [1, 3, 5], 'reminder_days' => [1, 5],
        'internal_reminders_enabled' => true, 'reminder_time' => '07:15', 'birth_date' => '1990-01-02']);
    expect(Exercise::query()->where('owner_user_id', $user->id)->count())->toBe(2);
    $bench = Exercise::query()->where('system_key', 'bench-press')->sole();
    $own = Exercise::query()->where('owner_user_id', $user->id)->where('normalized_name', 'EJERCICIO SINTÉTICO PROPIO')->sole();
    $snapshot = Exercise::query()->where('owner_user_id', $user->id)->where('normalized_name', 'ELEVACIÓN SINTÉTICA')->sole();
    $routine = Routine::query()->with(['slots.options', 'slots.sets'])->sole();
    expect($routine->slots)->toHaveCount(1)->and($routine->slots[0]->options->pluck('exercise_id')->all())->toBe([$bench->id, $own->id, $snapshot->id]);
    expect($routine->slots[0]->sets[0]->payload())->toMatchArray(['set_type' => 'R', 'set_kind' => 'dropset', 'planned_drops' => 2,
        'target_weight_kg' => 80.0, 'target_reps' => 8, 'target_rpe' => 8.0, 'rest_seconds' => 120]);
    $plan = TrainingSchedule::query()->where('kind', 'active')->with('days')->sole();
    $template = TrainingSchedule::query()->where('kind', 'template')->with('days')->sole();
    expect($plan->weeks_count)->toBe(2)->and($plan->manual_active_week)->toBe(1)->and($plan->days)->toHaveCount(4)
        ->and($template->weeks_count)->toBe(2)->and($template->days)->toHaveCount(2);
    $workout = Workout::query()->where('session_type', 'strength')->with(Workout::RELATIONS)->sole();
    expect($workout->status)->toBe('completed')->and($workout->effort_scale)->toBe('rir')
        ->and($workout->started_at->toISOString())->toBe('2026-10-12T08:00:00.000000Z')
        ->and($workout->completed_at->toISOString())->toBe('2026-10-12T09:00:00.000000Z')
        ->and($workout->local_date->toDateString())->toBe('2026-10-12')
        ->and($workout->exercises->pluck('exercise_id')->all())->toBe([$bench->id, $own->id, $bench->id, $snapshot->id])
        ->and($workout->exercises[0]->exercise_name_snapshot)->toBe('Instantánea sintética anterior')
        ->and($workout->exercises[0]->allSets)->toHaveCount(3)
        ->and($workout->exercises[0]->mainSets()[0]->completed_at->toISOString())->toBe('2026-10-12T08:30:00.000000Z');
    expect(WorkoutSet::query()->count())->toBe(6)->and(WorkoutSet::query()->whereNull('parent_set_id')->count())->toBe(4);
    $cardio = Workout::query()->where('session_type', 'cardio')->with('cardio')->sole();
    expect($cardio->duration())->toBe(2700)->and($cardio->local_date->toDateString())->toBe('2026-10-13')
        ->and($cardio->completed_at->toISOString())->toBe('2026-10-13T22:15:00.000000Z')
        ->and($cardio->cardio->payload())->toEqual(['activity_type' => 'running', 'duration_seconds' => 2700,
            'distance_meters' => 5124, 'calories' => 300, 'average_heart_rate' => 150, 'steps' => 6000]);
    expect(BodyWeightEntry::query()->sole()->weight_kg)->toBe(80.25)
        ->and(BodyWeightEntry::query()->sole()->measured_at->toISOString())->toBe('2026-10-12T05:15:00.000000Z')
        ->and(StreakProtection::query()->sole()->reason)->toBe('sick');
    $best = PersonalBestProjection::query()->where('exercise_id', $bench->id)->sole();
    expect((float) $best->max_weight_kg)->toBe(100.0)->and((float) $best->max_estimated_1rm_kg)->toBe(112.5)
        ->and(ImportMapping::query()->count())->toBe(10)->and(ImportRun::query()->sole()->status)->toBe('completed');
    expect($report['source_totals'])->toEqual(['strength_sessions' => 1, 'cardio_sessions' => 1, 'completed_sets' => 4, 'weight_entries' => 1])
        ->and($report['destination_totals'])->toEqual($report['source_totals'])
        ->and($report['issues']['serie incompleta omitida']['count'])->toBe(1);
    $audit = AuditEntry::query()->where('action', 'zenith.import.completed')->sole();
    expect($audit->actor_type)->toBe(AuditEntry::ACTOR_SYSTEM)->and($audit->actor_user_id)->toBeNull();
    foreach ($audit->metadata as $value) {
        expect($value)->toBeInt();
    }
    foreach (['zenith_user_settings', 'migration_runs', 'migration_id_mappings', 'audit_entries'] as $table) {
        expect(json_encode(DB::table($table)->get(), JSON_THROW_ON_ERROR))->not->toContain('mcpKey', 'synthetic-forbidden-value', 'mcpCreatedAt', 'mcpRevokedAt');
    }
    expect(DB::table('zenith_achievements')->count())->toBe(0);
});

it('converts every source weight from pounds with half up rounding and reports unit discrepancies', function () {
    $user = zenithUser();
    $export = zenithImportExport(false);
    $report = runZenithImport($this, $user, $export, ['--weight-unit' => 'lb']);
    expect($report['weight_unit'])->toBe('lb')->and($report['issues']['unidad de ajustes distinta de la unidad de importación']['count'])->toBe(1)
        ->and(UserSettings::query()->sole()->target_weight_kg)->toBe(34.02)
        ->and(BodyWeightEntry::query()->sole()->weight_kg)->toBe(36.40)
        ->and((float) DB::table('zenith_routine_sets')->sole()->target_weight_kg)->toBe(36.29);
    $workout = Workout::query()->where('session_type', 'strength')->with(Workout::RELATIONS)->sole();
    expect($workout->exercises[0]->mainSets()[0]->weight_kg)->toBe(45.36)
        ->and($workout->exercises[0]->allSets->whereNotNull('parent_set_id')->pluck('weight_kg')->all())->toEqual([36.29, 27.22]);
});

it('uses the account timezone for dates, midnight rollover and weighing times', function () {
    $user = zenithUser();
    UserPreference::query()->create(['user_id' => $user->id, 'timezone' => 'America/New_York', 'locale' => 'es-ES', 'theme' => 'system']);
    $export = zenithImportExport(false);
    $export['collections']['workouts'][0]['date'] = '2026-10-12T02:00:00.000Z';
    $export['collections']['workouts'][0]['startTime'] = '23:45';
    $export['collections']['workouts'][0]['endTime'] = '00:30';
    $report = runZenithImport($this, $user, $export);
    $workout = Workout::query()->where('session_type', 'strength')->sole();
    expect($workout->local_date->toDateString())->toBe('2026-10-11')
        ->and($workout->started_at->toISOString())->toBe('2026-10-12T03:45:00.000000Z')
        ->and($workout->completed_at->toISOString())->toBe('2026-10-12T04:30:00.000000Z')
        ->and(BodyWeightEntry::query()->sole()->measured_at->toISOString())->toBe('2026-10-12T11:15:00.000000Z')
        ->and($report['issues']['hora de serie acotada al intervalo']['count'])->toBe(1);
});

it('imports legacy plans and both legacy template shapes and preserves the inferred anchor', function (string $shape) {
    $user = zenithUser();
    $export = zenithImportExport(false);
    $export['collections']['weekly_plan'] = ['id' => 'synthetic-owner', '0' => null, '1' => 'routine-source', '6' => 'routine-source'];
    $export['collections']['weekly_templates'] = [['id' => 'template-source', 'name' => 'Plantilla antigua sintética', $shape => ['2' => 'routine-source']]];
    runZenithImport($this, $user, $export);
    $plan = TrainingSchedule::query()->where('kind', 'active')->with('days')->sole();
    expect($plan->weeks_count)->toBe(1)->and($plan->start_date->toDateString())->toBe('2026-10-12')->and($plan->days)->toHaveCount(2)
        ->and(TrainingSchedule::query()->where('kind', 'template')->with('days')->sole()->days)->toHaveCount(1);
    $before = $plan->fresh()->getAttributes();
    $export['exported_at'] = '2026-10-21T17:00:00Z';
    runZenithImport($this, $user, $export);
    expect($plan->fresh()->getAttributes())->toEqual($before);
})->with(['days', 'plan']);

it('uses createdAt when the effective date is absent and caps both session and cardio durations', function () {
    $user = zenithUser();
    config(['zenith.max_workout_hours' => 1]);
    $export = emptyZenithImportExport();
    $export['collections']['workouts'] = [['id' => 'created-fallback', 'title' => 'Cardio histórico sintético', 'createdAt' => '2020-01-01T12:00:00.789Z',
        'sessionType' => 'cardio', 'endTime' => '16:00', 'cardioStats' => ['type' => 'Bici Estática', 'duration' => 10000, 'distance' => 1.0005]]];
    $report = runZenithImport($this, $user, $export);
    $workout = Workout::query()->with('cardio')->sole();
    expect($workout->started_at->toISOString())->toBe('2020-01-01T12:00:00.000000Z')
        ->and($workout->completed_at->toISOString())->toBe('2020-01-01T13:00:00.000000Z')
        ->and($workout->cardio->getAttribute('activity_type'))->toBe('stationary_bike')
        ->and($workout->cardio->getAttribute('duration_seconds'))->toBe(3600)
        ->and($workout->cardio->getAttribute('distance_meters'))->toBe(1001)
        ->and($report['issues']['duración de sesión acotada']['count'])->toBe(1)
        ->and($report['issues']['duración de cardio acotada']['count'])->toBe(1);
});

it('supports explicit cardio aliases in the same units and reports conflicting values', function () {
    $user = zenithUser();
    $export = emptyZenithImportExport();
    $export['collections']['workouts'] = [['id' => 'cardio-alias', 'title' => 'Cardio sintético con alias', 'date' => '2026-10-12', 'sessionType' => 'cardio',
        'cardioStats' => ['type' => 'Caminar', 'durationMinutes' => 30, 'distanceKm' => 2.5005, 'averageHeartRate' => 100]]];
    runZenithImport($this, $user, $export);
    expect(Workout::query()->with('cardio')->sole()->cardio->payload())->toMatchArray(['duration_seconds' => 1800, 'distance_meters' => 2501, 'average_heart_rate' => 100]);
    $export['collections']['workouts'][0]['cardioStats']['duration'] = 40;
    $report = runZenithImport($this, $user, $export, exit: 2);
    expect($report['issues']['campos de cardio contradictorios: duration']['count'])->toBe(1)
        ->and(Workout::query()->with('cardio')->sole()->cardio->getAttribute('duration_seconds'))->toBe(1800);
});
