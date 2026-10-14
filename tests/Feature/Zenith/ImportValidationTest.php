<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Platform\Accounts\Models\UserPreference;
use Platform\Applications\Models\UserApplication;
use Platform\Audit\Models\AuditEntry;
use Platform\Identity\Enums\UserStatus;
use Zenith\BodyWeight\Models\BodyWeightEntry;
use Zenith\Exercises\Models\Exercise;
use Zenith\Imports\Models\ImportMapping;
use Zenith\Imports\Models\ImportRun;
use Zenith\Settings\Models\UserSettings;
use Zenith\Workouts\Models\Workout;

require_once __DIR__.'/ImportFixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-15T12:00:00Z'));
});

afterEach(function () {
    cleanupZenithImportFiles($this);
});

it('simulates the full import with identical report counts and no persisted rows', function () {
    $user = zenithUser();
    $beforeExercises = Exercise::query()->count();
    $beforeAudits = AuditEntry::query()->count();
    $report = runZenithImport($this, $user, zenithImportExport(), ['--dry-run' => true], 2);
    expect($report['dry_run'])->toBeTrue()->and($report['destination_totals']['strength_sessions'])->toBe(1)
        ->and($report['collections']['workouts']['created'])->toBe(2)
        ->and(Workout::query()->count())->toBe(0)->and(UserSettings::query()->count())->toBe(0)
        ->and(BodyWeightEntry::query()->count())->toBe(0)->and(ImportMapping::query()->count())->toBe(0)
        ->and(ImportRun::query()->count())->toBe(0)->and(Exercise::query()->count())->toBe($beforeExercises)
        ->and(AuditEntry::query()->count())->toBe($beforeAudits);
});

it('rolls back all earlier collections when persistence fails halfway', function () {
    $user = zenithUser();
    $file = zenithImportFile($this, zenithImportExport(false));
    $beforeExercises = Exercise::query()->count();
    DB::statement("ALTER TABLE zenith_workouts ADD CONSTRAINT reject_import_test_workout CHECK (name <> 'Sesión sintética')");
    try {
        $this->artisan('zenith:import', ['file' => $file, '--user' => $user->email])->assertExitCode(1);
        foreach (['zenith_user_settings', 'zenith_routines', 'zenith_routine_slots', 'zenith_training_schedules', 'zenith_workouts',
            'zenith_personal_best_projections', 'migration_runs', 'migration_id_mappings'] as $table) {
            expect(DB::table($table)->count())->toBe(0);
        }
        expect(Exercise::query()->count())->toBe($beforeExercises)
            ->and(AuditEntry::query()->where('action', 'zenith.import.completed')->count())->toBe(0);
    } finally {
        DB::statement('ALTER TABLE zenith_workouts DROP CONSTRAINT reject_import_test_workout');
    }
});

it('ignores and counts foreign documents without treating them as owner omissions', function () {
    $user = zenithUser();
    $export = emptyZenithImportExport();
    $export['collections']['custom_exercises'] = [['id' => 'foreign-id', 'userId' => 'other-owner', 'name' => 'Ignorado sintético', 'muscle' => 'PECHO', 'type' => 'BARRA']];
    $report = runZenithImport($this, $user, $export);
    expect($report['collections']['custom_exercises'])->toMatchArray(['read' => 1, 'foreign' => 1, 'omitted' => 1, 'created' => 0])
        ->and($report['omissions'])->toBe(0)->and(Exercise::query()->where('owner_user_id', $user->id)->count())->toBe(0)
        ->and(ImportMapping::query()->count())->toBe(0);
});

it('rejects invalid envelopes and document ids before any changes', function (string $fault) {
    $user = zenithUser();
    $export = zenithImportExport(false);
    match ($fault) {
        'version' => $export['version'] = 2,
        'format' => $export['format'] = 'unknown',
        'owner' => $export['owner_uid'] = '',
        'exported_at' => $export['exported_at'] = '2026-02-30T17:00:00Z',
        'duplicate' => $export['collections']['workouts'][] = $export['collections']['workouts'][0],
        'id' => $export['collections']['workouts'][0]['id'] = null,
        'list' => $export['collections']['workouts'] = ['bad' => $export['collections']['workouts'][0]],
        default => null,
    };
    if ($fault === 'partial') {
        unset($export['collections']['streak_protections']);
    }
    $file = zenithImportFile($this, $export);
    if ($fault === 'json') {
        file_put_contents($file, '{invalid');
    }
    $this->artisan('zenith:import', ['file' => $file, '--user' => $user->email, '--prune' => true])->assertExitCode(1);
    expect(Workout::query()->count())->toBe(0)->and(UserSettings::query()->count())->toBe(0)
        ->and(ImportRun::query()->count())->toBe(0)->and(ImportMapping::query()->count())->toBe(0);
})->with(['version', 'format', 'owner', 'exported_at', 'duplicate', 'id', 'list', 'partial', 'json']);

it('requires an existing active account with Zenith available and a known weight unit', function (string $fault) {
    $user = $fault === 'no-zenith' ? userWithoutZenith() : zenithUser();
    if ($fault === 'disabled') {
        $user->status = UserStatus::DISABLED;
        $user->save();
    }
    $options = ['file' => zenithImportFile($this, zenithImportExport(false)), '--user' => $user->email];
    if ($fault === 'missing') {
        unset($options['--user']);
    } elseif ($fault === 'unknown') {
        $options['--user'] = 'synthetic-missing@example.test';
    } elseif ($fault === 'unit') {
        $options['--weight-unit'] = 'oz';
    }
    $this->artisan('zenith:import', $options)->assertExitCode(1);
    expect(ImportRun::query()->count())->toBe(0)->and(Workout::query()->count())->toBe(0);
})->with(['missing', 'unknown', 'no-zenith', 'disabled', 'unit']);

it('rejects report paths that overwrite the input and leaves the export unchanged', function () {
    $user = zenithUser();
    $file = zenithImportFile($this, zenithImportExport(false));
    $before = file_get_contents($file);
    $this->artisan('zenith:import', ['file' => $file, '--user' => $user->email, '--report' => $file])->assertExitCode(1);
    expect(file_get_contents($file))->toBe($before)->and(ImportRun::query()->count())->toBe(0);
});

it('conserva ajustes inválidos con incidencias e ignora el antiguo objetivo semanal', function () {
    $user = zenithUser();
    runZenithImport($this, $user, zenithImportExport(false));
    $export = emptyZenithImportExport();
    $export['collections']['user_settings'] = ['id' => 'synthetic-owner', 'unit' => 'oz', 'height' => 'no number', 'targetWeight' => -2,
        'birthDate' => '2026-02-30', 'availableDays' => [1, 8], 'notificationEnabled' => 'yes', 'notificationTime' => '25:10', 'weeklyTarget' => 20];
    $report = runZenithImport($this, $user, $export, exit: 2);
    expect(UserSettings::query()->sole()->payload())->toMatchArray(['height_cm' => 175.0, 'target_weight_kg' => 75.0, 'birth_date' => '1990-01-02',
        'available_days' => [1, 3, 5], 'internal_reminders_enabled' => true, 'reminder_time' => '07:15', 'weight_unit' => 'kg'])
        ->and(array_key_exists('weekly_workout_goal', UserSettings::query()->sole()->payload()))->toBeFalse()
        ->and(array_key_exists('objetivo semanal acotado', $report['issues']))->toBeFalse();
});

it('omits impossible sessions and unresolved references and caps grouped source examples at five', function () {
    $user = zenithUser();
    $export = emptyZenithImportExport();
    for ($index = 0; $index < 7; $index++) {
        $export['collections']['workouts'][] = ['id' => 'missing-date-'.$index, 'name' => 'Inválida sintética'];
    }
    $export['collections']['workouts'][] = ['id' => 'no-snapshot', 'name' => 'Sin referencia sintética', 'date' => '2026-10-12',
        'exercises' => [['id' => 'unresolved', 'sets' => [['reps' => 10, 'weight' => 1]]]]];
    $export['collections']['workouts'][] = ['id' => 'bad-cardio', 'name' => 'Cardio inválido sintético', 'date' => '2026-10-12', 'sessionType' => 'cardio', 'cardioStats' => ['duration' => 0]];
    $report = runZenithImport($this, $user, $export, exit: 2);
    expect($report['collections']['workouts']['omitted'])->toBe(9)
        ->and($report['issues']['workouts: fecha u horas inválidas']['count'])->toBe(7)
        ->and($report['issues']['workouts: fecha u horas inválidas']['examples'])->toHaveCount(5)
        ->and(Workout::query()->count())->toBe(0);
});

it('truncates configured routine limits and converts missing planned routines to rest', function () {
    $user = zenithUser();
    config(['zenith.max_options_per_slot' => 2, 'zenith.max_sets_per_slot' => 1, 'zenith.max_drops_per_set' => 1]);
    $export = zenithImportExport(false);
    $export['collections']['routines'][0]['exercises'][0]['sets'][] = ['weight' => 20, 'reps' => 10];
    $export['collections']['weekly_plan']['weeksCount'] = 20;
    $export['collections']['weekly_plan']['weeks']['0']['2'] = 'not-imported';
    $report = runZenithImport($this, $user, $export, exit: 2);
    expect(DB::table('zenith_routine_slot_options')->count())->toBe(2)->and(DB::table('zenith_routine_sets')->count())->toBe(1)
        ->and(DB::table('zenith_routine_sets')->sole()->planned_drops)->toBe(1)
        ->and(DB::table('zenith_training_schedules')->where('kind', 'active')->sole()->weeks_count)->toBe(12)
        ->and($report['issues']['rutina no importada convertida en descanso']['count'])->toBe(1);
});

it('reports ambiguous or nonexistent local times rather than choosing a daylight saving offset', function (string $day, string $issue) {
    $user = zenithUser();
    $this->travelTo(CarbonImmutable::parse('2026-11-01T12:00:00Z'));
    UserPreference::query()->create(['user_id' => $user->id, 'timezone' => 'Europe/Madrid', 'locale' => 'es-ES', 'theme' => 'system']);
    $export = emptyZenithImportExport();
    $export['collections']['workouts'] = [['id' => 'dst-session', 'name' => 'Cambio de horario sintético', 'date' => $day, 'startTime' => '02:30', 'endTime' => '04:00',
        'exercises' => [['id' => 'bench-press', 'sets' => [['weight' => 40, 'reps' => 5]]]]]];
    $report = runZenithImport($this, $user, $export, exit: 2);
    expect($report['issues'][$issue]['count'])->toBe(1)->and(Workout::query()->count())->toBe(0);
})->with([['2026-03-29', 'hora local inexistente'], ['2026-10-25', 'hora local ambigua']]);

it('keeps a prior imported row when the document is still present but invalid even with pruning', function () {
    $user = zenithUser();
    $export = zenithImportExport(false);
    runZenithImport($this, $user, $export);
    $workout = Workout::query()->where('session_type', 'strength')->sole();
    $before = $workout->fresh()->getAttributes();
    unset($export['collections']['workouts'][0]['date']);
    $report = runZenithImport($this, $user, $export, ['--prune' => true], 2);
    expect($workout->fresh()->getAttributes())->toEqual($before)->and($report['collections']['workouts']['pruned'])->toBe(0);
});

it('includes aggregated identifiers but never individual names, weights or notes in reports', function () {
    $user = zenithUser();
    $report = runZenithImport($this, $user, zenithImportExport(), exit: 2);
    $encoded = json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    expect($encoded)->not->toContain('Instantánea sintética anterior', 'Nota sintética', 'Pesaje sintético', 'synthetic-forbidden-value');
    $summary = ImportRun::query()->sole()->summary;
    foreach ($summary['issues'] as $issue) {
        expect($issue['examples'])->toBe([]);
    }
});

it('selects the active account when a deleted account shares its email and does not activate Zenith', function () {
    zenithUser(['email' => 'synthetic-choice@example.test', 'status' => UserStatus::DISABLED])->delete();
    $user = zenithUser(['email' => 'synthetic-choice@example.test']);
    UserApplication::query()->where('user_id', $user->id)->update(['activated_at' => null]);
    runZenithImport($this, $user, zenithImportExport(false));
    expect(ImportRun::query()->sole()->user_id)->toBe($user->id)
        ->and(UserApplication::query()->where('user_id', $user->id)->sole()->activated_at)->toBeNull();
});
