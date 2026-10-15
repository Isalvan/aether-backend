<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Zenith\BodyWeight\Models\BodyWeightEntry;
use Zenith\Exercises\Models\Exercise;
use Zenith\Imports\ImportReport;
use Zenith\Imports\Models\ImportMapping;
use Zenith\Streak\Models\StreakProtection;

require_once __DIR__.'/Fixtures.php';
require_once __DIR__.'/ImportFixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-15T12:00:00Z'));
});

afterEach(function () {
    cleanupZenithImportFiles($this);
});

it('preserves API weights, protections and exercises adopted by an import when pruning', function () {
    $user = zenithUser();
    loginZenith($this, $user);
    $weight = $this->putJson('/api/v1/zenith/body-weight/2026-10-12', ['weight_kg' => 80])->assertCreated()->json('data');
    $protection = $this->putJson('/api/v1/zenith/streak-protections/2026-10-11', ['reason' => 'sick'])->assertCreated()->json('data');
    $exercise = $this->postJson('/api/v1/zenith/exercises', ['name' => 'Ejercicio API sintético', 'muscle_code' => 'back', 'equipment_code' => 'dumbbell'])
        ->assertCreated()->json('data');
    $exerciseBefore = Exercise::query()->findOrFail($exercise['id'])->getAttributes();
    $export = emptyZenithImportExport();
    $export['collections']['weight_entries'] = [['id' => '2026-10-12', 'weight' => 80.25]];
    $export['collections']['streak_protections'] = [['id' => '2026-10-11', 'reason' => 'vacation']];
    $export['collections']['custom_exercises'] = [['id' => 'api-exercise', 'name' => 'EJERCICIO API SINTÉTICO', 'muscle' => 'ESPALDA', 'type' => 'MANCUERNA']];
    runZenithImport($this, $user, $export);
    $targets = ['weight_entries' => $weight['id'], 'streak_protections' => $protection['id'], 'custom_exercises' => $exercise['id']];
    foreach ($targets as $entity => $targetId) {
        $mapping = ImportMapping::query()->where('user_id', $user->id)->where('source_entity', $entity)->sole();
        expect($mapping->target_id)->toBe($targetId)->and($mapping->created_by_import)->toBeFalse();
    }
    expect(Exercise::query()->findOrFail($exercise['id'])->getAttributes())->toEqual($exerciseBefore);

    // Updating the same destination must not change its provenance to importer-owned.
    $export['collections']['weight_entries'][0]['weight'] = 81;
    $export['collections']['streak_protections'][0]['reason'] = 'personal';
    runZenithImport($this, $user, $export);
    $weightBefore = BodyWeightEntry::query()->findOrFail($weight['id'])->getAttributes();
    $protectionBefore = StreakProtection::query()->findOrFail($protection['id'])->getAttributes();
    $report = runZenithImport($this, $user, emptyZenithImportExport(), ['--prune' => true]);
    expect(BodyWeightEntry::query()->findOrFail($weight['id'])->getAttributes())->toEqual($weightBefore)
        ->and(StreakProtection::query()->findOrFail($protection['id'])->getAttributes())->toEqual($protectionBefore)
        ->and(Exercise::query()->findOrFail($exercise['id'])->getAttributes())->toEqual($exerciseBefore);
    foreach ($targets as $entity => $targetId) {
        expect($report['collections'][$entity])->toMatchArray(['missing' => 1, 'pruned' => 0])
            ->and($report['issues'][$entity.': destino existente no eliminado por la poda']['count'])->toBe(1)
            ->and(ImportMapping::query()->where('source_entity', $entity)->sole()->created_by_import)->toBeFalse();
    }
});

it('remaps daily records recreated by the API even when the source document is unchanged', function (string $entity, string $route, array $document, array $body) {
    $user = zenithUser();
    loginZenith($this, $user);
    $export = emptyZenithImportExport();
    $export['collections'][$entity] = [$document];
    runZenithImport($this, $user, $export);
    $mapping = ImportMapping::query()->where('source_entity', $entity)->sole();
    $oldId = $mapping->target_id;
    expect($mapping->created_by_import)->toBeTrue();
    $this->deleteJson($route)->assertNoContent();
    $replacement = $this->putJson($route, $body)->assertCreated()->json('data');
    expect($replacement['id'])->not->toBe($oldId);
    runZenithImport($this, $user, $export);
    expect($mapping->fresh()->target_id)->toBe($replacement['id'])->and($mapping->fresh()->created_by_import)->toBeFalse();
    $report = runZenithImport($this, $user, emptyZenithImportExport(), ['--prune' => true]);
    expect(DB::table($mapping->target_table)->where('id', $replacement['id'])->exists())->toBeTrue()
        ->and($report['collections'][$entity]['pruned'])->toBe(0);
})->with([
    ['weight_entries', '/api/v1/zenith/body-weight/2026-10-12', ['id' => '2026-10-12', 'weight' => 80], ['weight_kg' => 81]],
    ['streak_protections', '/api/v1/zenith/streak-protections/2026-10-11', ['id' => '2026-10-11', 'reason' => 'sick'], ['reason' => 'vacation']],
]);

it('migrates legacy provenance idempotently and treats unknown destinations as importer-owned', function () {
    $user = zenithUser();
    $export = emptyZenithImportExport();
    $export['collections']['weight_entries'] = [['id' => '2026-10-12', 'weight' => 80]];
    runZenithImport($this, $user, $export);
    $mapping = ImportMapping::query()->where('source_entity', 'weight_entries')->sole();
    $migration = require database_path('migrations/2026_10_14_170000_add_created_by_import_to_migration_id_mappings.php');
    $migration->up();
    expect($mapping->fresh()->created_by_import)->toBeTrue();
    $migration->down();
    $migration->down();
    expect(Schema::hasColumn('migration_id_mappings', 'created_by_import'))->toBeFalse();
    $migration->up();
    $migration->up();
    expect($mapping->fresh()->created_by_import)->toBeNull();
    $export['collections']['weight_entries'][0]['weight'] = 81;
    runZenithImport($this, $user, $export);
    expect($mapping->fresh()->created_by_import)->toBeNull();
    $report = runZenithImport($this, $user, emptyZenithImportExport(), ['--prune' => true]);
    expect(BodyWeightEntry::query()->whereKey($mapping->target_id)->exists())->toBeFalse()
        ->and($report['collections']['weight_entries']['pruned'])->toBe(1);
});

it('separates a changed exercise from a shared destination and remains unchanged on repetition', function (int $changedIndex, bool $existingDestination) {
    $user = zenithUser();
    $export = emptyZenithImportExport();
    $original = ['name' => 'Ejercicio compartido sintético', 'muscle' => 'PECHO', 'type' => 'BARRA'];
    $export['collections']['custom_exercises'] = [['id' => 'source-a', ...$original], ['id' => 'source-b', ...$original]];
    runZenithImport($this, $user, $export);
    $a = ImportMapping::query()->where('source_id', 'source-a')->sole();
    $b = ImportMapping::query()->where('source_id', 'source-b')->sole();
    expect($a->target_id)->toBe($b->target_id)->and($a->created_by_import)->toBeTrue()->and($b->created_by_import)->toBeFalse();
    $originalId = $a->target_id;
    $before = Exercise::query()->findOrFail($originalId)->getAttributes();
    $newName = 'Ejercicio modificado sintético';
    $existingId = null;
    if ($existingDestination) {
        loginZenith($this, $user);
        $existingId = $this->postJson('/api/v1/zenith/exercises', ['name' => $newName, 'muscle_code' => 'chest', 'equipment_code' => 'barbell'])
            ->assertCreated()->json('data.id');
    }
    $export['collections']['custom_exercises'][$changedIndex]['name'] = $newName;
    runZenithImport($this, $user, $export);
    $changed = ($changedIndex === 0 ? $a : $b)->fresh();
    $retained = ($changedIndex === 0 ? $b : $a)->fresh();
    expect($changed->target_id)->not->toBe($originalId)->and($retained->target_id)->toBe($originalId)
        ->and(Exercise::query()->findOrFail($originalId)->getAttributes())->toEqual($before)
        ->and(Exercise::query()->findOrFail($changed->target_id)->name)->toBe($newName)
        ->and($changed->created_by_import)->toBe(! $existingDestination)
        ->and(Exercise::query()->where('owner_user_id', $user->id)->count())->toBe(2);
    if ($existingDestination) {
        expect($changed->target_id)->toBe($existingId);
    }
    $exercisesBefore = Exercise::query()->where('owner_user_id', $user->id)->orderBy('id')->get()->toArray();
    $mappingsBefore = ImportMapping::query()->orderBy('id')->get()->toArray();
    $this->travel(1)->hours();
    $again = runZenithImport($this, $user, $export);
    expect($again['collections']['custom_exercises'])->toMatchArray(['created' => 0, 'updated' => 0, 'unchanged' => 2])
        ->and(Exercise::query()->where('owner_user_id', $user->id)->orderBy('id')->get()->toArray())->toEqual($exercisesBefore)
        ->and(ImportMapping::query()->orderBy('id')->get()->toArray())->toEqual($mappingsBefore);
})->with([[0, false], [0, true], [1, false], [1, true]]);

it('creates a separate exercise when the source changes an exercise adopted from the API', function () {
    $user = zenithUser();
    loginZenith($this, $user);
    $api = $this->postJson('/api/v1/zenith/exercises', ['name' => 'Ejercicio API sintético', 'muscle_code' => 'chest', 'equipment_code' => 'barbell'])
        ->assertCreated()->json('data');
    $before = Exercise::query()->findOrFail($api['id'])->getAttributes();
    $export = emptyZenithImportExport();
    $export['collections']['custom_exercises'] = [['id' => 'api-source', 'name' => $api['name'], 'muscle' => 'PECHO', 'type' => 'BARRA']];
    runZenithImport($this, $user, $export);
    $mapping = ImportMapping::query()->where('source_id', 'api-source')->sole();
    expect($mapping->created_by_import)->toBeFalse();
    $export['collections']['custom_exercises'][0]['name'] = 'Otro ejercicio sintético';
    runZenithImport($this, $user, $export);
    $mapping->refresh();
    expect($mapping->target_id)->not->toBe($api['id'])->and($mapping->created_by_import)->toBeTrue()
        ->and(Exercise::query()->findOrFail($api['id'])->getAttributes())->toEqual($before)
        ->and(Exercise::query()->findOrFail($mapping->target_id)->name)->toBe('Otro ejercicio sintético');
    $again = runZenithImport($this, $user, $export);
    expect($again['collections']['custom_exercises']['unchanged'])->toBe(1);
    runZenithImport($this, $user, emptyZenithImportExport(), ['--prune' => true]);
    expect(Exercise::query()->findOrFail($api['id'])->getAttributes())->toEqual($before)
        ->and(Exercise::withTrashed()->findOrFail($mapping->target_id)->trashed())->toBeTrue();
});

it('hashes free-form source identifiers in console output and the JSON report', function () {
    $user = zenithUser();
    $id = 'Texto personal sintético con espacios';
    $safeId = '#'.substr(hash('sha256', $id), 0, 12);
    $export = emptyZenithImportExport();
    $export['collections']['workouts'] = [['id' => $id, 'name' => 'Sesión sin fecha sintética']];
    $file = zenithImportFile($this, $export);
    $report = $file.'-report.json';
    rememberZenithImportFile($this, $report);
    $this->artisan('zenith:import', ['file' => $file, '--user' => $user->email, '--report' => $report])
        ->expectsOutputToContain($safeId)->doesntExpectOutputToContain($id)->assertExitCode(2);
    $json = file_get_contents($report);
    expect($json)->not->toContain($id)->and($json)->toContain($safeId);
    $payload = json_decode($json, true, 128, JSON_THROW_ON_ERROR);
    expect($payload['issues']['workouts: fecha u horas inválidas']['examples'])->toBe([$safeId]);
});

it('limits readable report examples to Firestore identifiers and dates', function () {
    $report = new ImportReport('kg', false, false);
    foreach (['Firestore_id-123', '2026-10-12', str_repeat('a', 64)] as $id) {
        $report->issue('safe', $id);
    }
    expect($report->issues['safe']['examples'])->toBe(['Firestore_id-123', '2026-10-12', str_repeat('a', 64)]);
    foreach (['id with spaces', str_repeat('a', 65), "id\n", '<info>synthetic</info>', 'identificador-sintético'] as $id) {
        $report->issue('unsafe', $id);
        $report->issue('unsafe', $id);
    }
    $examples = $report->issues['unsafe']['examples'];
    expect($report->issues['unsafe']['count'])->toBe(10)->and($examples)->toHaveCount(5);
    foreach ($examples as $example) {
        expect($example)->toMatch('/^#[a-f0-9]{12}$/D');
    }
});
