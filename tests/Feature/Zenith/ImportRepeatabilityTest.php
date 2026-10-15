<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Zenith\Exercises\Models\Exercise;
use Zenith\Imports\Models\ImportMapping;
use Zenith\Imports\Models\ImportRun;
use Zenith\PersonalBests\Models\PersonalBestProjection;
use Zenith\Planning\Models\TrainingSchedule;
use Zenith\Routines\Models\Routine;
use Zenith\Workouts\Models\Workout;

require_once __DIR__.'/ImportFixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-15T12:00:00Z'));
});

afterEach(function () {
    cleanupZenithImportFiles($this);
});

it('leaves every canonical row, child id, mapping and record unchanged on repetition', function () {
    $user = zenithUser();
    $export = zenithImportExport();
    $first = runZenithImport($this, $user, $export, exit: 2);
    $tables = ['zenith_user_settings', 'zenith_exercises', 'zenith_routines', 'zenith_routine_slots', 'zenith_routine_slot_options', 'zenith_routine_sets',
        'zenith_training_schedules', 'zenith_training_schedule_days', 'zenith_workouts', 'zenith_workout_exercises', 'zenith_workout_sets',
        'zenith_cardio_details', 'zenith_body_weight_entries', 'zenith_streak_protections', 'zenith_personal_best_projections', 'migration_id_mappings'];
    $before = [];
    foreach ($tables as $table) {
        $before[$table] = DB::table($table)->orderBy(in_array($table, ['zenith_user_settings'], true) ? 'user_id' : ($table === 'zenith_cardio_details' ? 'workout_id' : 'id'))->get()->toArray();
    }
    $this->travel(1)->hours();
    $export['exported_at'] = '2026-10-15T13:00:00Z';
    $export['collections']['workouts'][0]['updatedAt'] = '2026-10-15T13:00:00Z';
    $export['collections']['user_settings']['mcpKey'] = 'another-synthetic-forbidden-value';
    $export['collections']['user_settings'] = array_reverse($export['collections']['user_settings'], true);
    $second = runZenithImport($this, $user, $export, exit: 2);
    foreach ($tables as $table) {
        expect(DB::table($table)->orderBy($table === 'zenith_user_settings' ? 'user_id' : ($table === 'zenith_cardio_details' ? 'workout_id' : 'id'))->get()->toArray())->toEqual($before[$table]);
    }
    expect($second['destination_totals'])->toEqual($first['destination_totals'])->and($second['collections']['workouts']['unchanged'])->toBe(2)
        ->and($second['collections']['routines']['unchanged'])->toBe(1)->and(ImportRun::query()->count())->toBe(2);
    foreach ($second['collections'] as $counts) {
        expect($counts['created'])->toBe(0)->and($counts['updated'])->toBe(0);
    }
});

it('updates a changed session, adds a new one, reports missing history and prunes only when requested', function (bool $prune) {
    $user = zenithUser();
    $export = zenithImportExport(false);
    runZenithImport($this, $user, $export);
    $strength = Workout::query()->where('session_type', 'strength')->sole();
    $cardio = Workout::query()->where('session_type', 'cardio')->sole();
    $export['collections']['workouts'][0]['exercises'][0]['sets'][0]['weight'] = 60;
    $new = $export['collections']['workouts'][0];
    $new['id'] = 'new-strength-source';
    $new['exercises'] = [['id' => 'bench-press', 'name' => 'PRESS DE BANCA', 'muscle' => 'PECHO', 'type' => 'BARRA', 'sets' => [['weight' => 70, 'reps' => 1]]]];
    $export['collections']['workouts'] = [$export['collections']['workouts'][0], $new];
    $report = runZenithImport($this, $user, $export, ['--prune' => $prune]);
    expect($report['collections']['workouts'])->toMatchArray(['created' => 1, 'updated' => 1, 'missing' => 1, 'pruned' => $prune ? 1 : 0])
        ->and($strength->fresh()->id)->toBe($strength->id)->and($strength->fresh()->version)->toBe(2)
        ->and(Workout::query()->whereKey($cardio->id)->exists())->toBe(! $prune)
        ->and(Workout::query()->count())->toBe($prune ? 2 : 3)
        ->and((float) PersonalBestProjection::query()->where('exercise_id', Exercise::query()->where('system_key', 'bench-press')->sole()->id)->sole()->max_weight_kg)->toBe(70.0);
    $again = runZenithImport($this, $user, $export, ['--prune' => $prune]);
    expect($again['collections']['workouts']['unchanged'])->toBe(2)->and($again['collections']['workouts']['pruned'])->toBe(0);
})->with([false, true]);

it('replaces changed routines completely while keeping their header id', function () {
    $user = zenithUser();
    $export = zenithImportExport(false);
    runZenithImport($this, $user, $export);
    $routine = Routine::query()->sole();
    $export['collections']['routines'][0]['exercises'] = [['id' => 'squat', 'sets' => [['weight' => 40, 'reps' => 12]]]];
    $report = runZenithImport($this, $user, $export);
    expect($report['collections']['routines']['updated'])->toBe(1)->and($routine->fresh()->id)->toBe($routine->id)
        ->and($routine->fresh()->version)->toBe(2)
        ->and($routine->fresh()->load('slots.options.exercise')->slots[0]->options[0]->exercise->system_key)->toBe('squat');
});

it('prunes missing daily entries and soft deletes routines, templates and unused exercises', function () {
    $user = zenithUser();
    $export = zenithImportExport(false);
    $export['collections']['custom_exercises'][] = ['id' => 'unused-own', 'name' => 'Propio sin uso sintético', 'muscle' => 'CORE', 'type' => 'PESO CORPORAL'];
    runZenithImport($this, $user, $export);
    $routine = Routine::query()->sole();
    $template = TrainingSchedule::query()->where('kind', 'template')->sole();
    $usedId = ImportMapping::query()->where('source_entity', 'custom_exercises')->where('source_id', 'custom-source')->sole()->target_id;
    $unusedId = ImportMapping::query()->where('source_id', 'unused-own')->sole()->target_id;
    $export = emptyZenithImportExport();
    // Keep the strength session using the custom exercise, so it must be archived rather than soft deleted.
    $export['collections']['workouts'] = [zenithImportExport(false)['collections']['workouts'][0]];
    runZenithImport($this, $user, $export, ['--prune' => true]);
    expect(DB::table('zenith_body_weight_entries')->count())->toBe(0)->and(DB::table('zenith_streak_protections')->count())->toBe(0)
        ->and(Routine::withTrashed()->find($routine->id)->trashed())->toBeTrue()
        ->and(TrainingSchedule::withTrashed()->find($template->id)->trashed())->toBeTrue()
        ->and(Exercise::withTrashed()->find($unusedId)->trashed())->toBeTrue()
        ->and(Exercise::query()->find($usedId)->is_active)->toBeFalse()
        ->and(Exercise::query()->find($usedId)->trashed())->toBeFalse();
});

it('isolates identical source ids between two accounts including snapshot fallbacks', function () {
    $first = zenithUser();
    $second = zenithUser();
    $export = zenithImportExport(false);
    runZenithImport($this, $first, $export);
    $before = Workout::query()->where('user_id', $first->id)->where('session_type', 'strength')->sole()->fresh()->getAttributes();
    runZenithImport($this, $second, $export);
    $a = ImportMapping::query()->where('user_id', $first->id)->where('source_entity', 'workouts')->where('source_id', 'strength-source')->sole();
    $b = ImportMapping::query()->where('user_id', $second->id)->where('source_entity', 'workouts')->where('source_id', 'strength-source')->sole();
    expect($a->target_id)->not->toBe($b->target_id)->and(Exercise::query()->whereNotNull('owner_user_id')->count())->toBe(4);
    runZenithImport($this, $second, emptyZenithImportExport(), ['--prune' => true]);
    expect(Workout::query()->where('user_id', $first->id)->where('session_type', 'strength')->sole()->getAttributes())->toEqual($before)
        ->and(Workout::query()->where('user_id', $second->id)->count())->toBe(0);
});
