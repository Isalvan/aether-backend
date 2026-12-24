<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Platform\Audit\Models\AuditEntry;
use Zenith\Exercises\Models\Exercise;
use Zenith\Routines\Models\Routine;

require_once __DIR__.'/Fixtures.php';

uses(RefreshDatabase::class);

it('seeds the 35 original and 384 illustrated system exercises idempotently using UUIDv7', function () {
    $migration = require database_path('migrations/2026_10_14_100001_seed_zenith_system_exercises.php');
    $migration->up();
    loginZenith($this, zenithUser());
    $this->getJson('/api/v1/zenith/exercises?scope=system&per_page=500')->assertOk()->assertJsonCount(419, 'data');
    expect(Exercise::query()->whereNull('owner_user_id')->count())->toBe(419);
    foreach (Exercise::query()->whereNull('owner_user_id')->get() as $exercise) {
        expect($exercise->id[14])->toBe('7')->and($exercise->system_key)->not->toBeNull();
    }
    expect(Exercise::query()->where('system_key', 'cable-pulldown')->sole()->equipment_code)->toBe('machine');
    $migration->down();
    // Solo se van los 35 originales; la biblioteca ilustrada es otra migración.
    expect(Exercise::query()->count())->toBe(384);
    $migration->up();
    expect(Exercise::query()->count())->toBe(419);
});

it('does not allow editing or deleting system exercises', function (string $method) {
    loginZenith($this, zenithUser());
    $exercise = Exercise::query()->where('system_key', 'bench-press')->sole();
    $before = $exercise->fresh()->getAttributes();
    $this->json($method, '/api/v1/zenith/exercises/'.$exercise->id, ['name' => 'Cambio'])
        ->assertForbidden()->assertExactJson(['message' => 'Los ejercicios del sistema no se pueden modificar.']);
    expect($exercise->fresh()->getAttributes())->toEqual($before);
})->with(['PATCH', 'DELETE']);

it('normalizes accents and whitespace, rejects own duplicates and permits matching the system', function () {
    $user = zenithUser();
    loginZenith($this, $user);
    $body = ['name' => "  Extensión\t  de  tríceps  ", 'muscle_code' => 'arms', 'equipment_code' => 'cable'];
    $created = $this->postJson('/api/v1/zenith/exercises', $body)->assertCreated()->json('data');
    expect(Exercise::query()->findOrFail($created['id'])->normalized_name)->toBe('EXTENSIÓN DE TRÍCEPS');
    $body['name'] = 'EXTENSIÓN DE TRÍCEPS';
    $this->postJson('/api/v1/zenith/exercises', $body)->assertUnprocessable()->assertJsonValidationErrors('name');
    $body['equipment_code'] = 'machine';
    $second = $this->postJson('/api/v1/zenith/exercises', $body)->assertCreated()->json('data');
    $this->patchJson('/api/v1/zenith/exercises/'.$second['id'], ['equipment_code' => 'cable'])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->patchJson('/api/v1/zenith/exercises/'.$created['id'], ['name' => 'extensión de tríceps'])->assertOk();
    $this->postJson('/api/v1/zenith/exercises', ['name' => 'PRESS DE BANCA', 'muscle_code' => 'chest', 'equipment_code' => 'barbell'])->assertCreated();
    expect(Exercise::query()->where('owner_user_id', $user->id)->count())->toBe(3);
});

it('filters literal normalized substrings, scope, muscle, equipment and archived status in stable order', function () {
    $user = zenithUser();
    $first = customZenithExercise($user, ['name' => 'A %_ extensión']);
    $second = customZenithExercise($user, ['name' => 'Z extensión', 'is_active' => false]);
    loginZenith($this, $user);
    $this->getJson('/api/v1/zenith/exercises?scope=custom&muscle=chest&equipment=barbell&search='.urlencode('  %_  extensión '))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $first->id);
    $this->getJson('/api/v1/zenith/exercises?scope=custom&status=archived')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $second->id);
    $this->getJson('/api/v1/zenith/exercises?scope=custom&status=all')->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $first->id)->assertJsonPath('data.1.id', $second->id);
    $this->getJson('/api/v1/zenith/exercises?scope=custom&muscle=legs')->assertJsonCount(0, 'data');
});

it('archives a referenced exercise and soft deletes it when only deleted routines reference it', function () {
    $user = zenithUser();
    $exercise = customZenithExercise($user);
    $routine = fixtureZenithRoutine($user, zenithDocument($exercise->id));
    loginZenith($this, $user);
    $this->deleteJson('/api/v1/zenith/exercises/'.$exercise->id)->assertOk()->assertJsonPath('data.is_active', false);
    expect($exercise->fresh()->is_active)->toBeFalse();
    $this->getJson('/api/v1/zenith/routines/'.$routine->id)->assertOk()->assertJsonPath('data.slots.0.options.0.exercise.is_active', false);
    $this->deleteJson('/api/v1/zenith/routines/'.$routine->id)->assertNoContent();
    $this->deleteJson('/api/v1/zenith/exercises/'.$exercise->id)->assertNoContent();
    expect(Exercise::withTrashed()->findOrFail($exercise->id)->trashed())->toBeTrue()
        ->and(Routine::withTrashed()->findOrFail($routine->id)->trashed())->toBeTrue();
    $this->getJson('/api/v1/zenith/exercises/'.$exercise->id)->assertNotFound();
    $this->postJson('/api/v1/zenith/exercises', ['name' => $exercise->name, 'muscle_code' => 'chest', 'equipment_code' => 'barbell'])->assertCreated();
    $actions = AuditEntry::query()->where('action', 'like', 'zenith.%')->orderBy('created_at')->pluck('action')->all();
    expect($actions)->toContain('zenith.exercise.archived', 'zenith.exercise.deleted', 'zenith.routine.deleted', 'zenith.exercise.created');
    foreach (AuditEntry::query()->where('action', 'like', 'zenith.%')->get() as $audit) {
        expect($audit->metadata)->toBe([]);
    }
});

it('counts archived exercises toward the configured limit and ignores protected fields', function () {
    $user = zenithUser();
    loginZenith($this, $user);
    config(['zenith.max_custom_exercises' => 1]);
    $fakeId = (string) Str::uuid7();
    $data = $this->postJson('/api/v1/zenith/exercises', [
        'name' => 'Propio', 'muscle_code' => 'core', 'equipment_code' => 'bodyweight',
        'user_id' => $fakeId, 'owner_user_id' => $fakeId, 'system_key' => 'forged',
        'version' => 9, 'is_active' => false, 'normalized_name' => 'FORGED',
        'created_at' => '1900-01-01', 'updated_at' => '1900-01-01', 'deleted_at' => '1900-01-01',
    ])->assertCreated()->assertJsonPath('data.system_key', null)->assertJsonPath('data.is_active', true)->assertJsonMissingPath('data.owner_user_id')->json('data');
    expect($data['id'])->not->toBe($fakeId)->and(Exercise::query()->findOrFail($data['id'])->owner_user_id)->toBe($user->id);
    $this->patchJson('/api/v1/zenith/exercises/'.$data['id'], ['is_active' => false, 'id' => $fakeId, 'system_key' => 'forged'])->assertOk()->assertJsonPath('data.id', $data['id']);
    $this->postJson('/api/v1/zenith/exercises', ['name' => 'Segundo', 'muscle_code' => 'core', 'equipment_code' => 'other'])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->deleteJson('/api/v1/zenith/exercises/'.$data['id'])->assertNoContent();
    $this->postJson('/api/v1/zenith/exercises', ['name' => 'Segundo', 'muscle_code' => 'core', 'equipment_code' => 'other'])->assertCreated();
});

it('audits explicit archiving but no edits, recovery or repeated archive', function () {
    $user = zenithUser();
    $exercise = customZenithExercise($user);
    loginZenith($this, $user);
    $url = '/api/v1/zenith/exercises/'.$exercise->id;
    $this->patchJson($url, ['name' => 'Nuevo nombre'])->assertOk();
    $this->patchJson($url, ['is_active' => false])->assertOk();
    $this->patchJson($url, ['is_active' => false])->assertOk();
    $this->patchJson($url, ['is_active' => true])->assertOk();
    $audit = AuditEntry::query()->where('action', 'like', 'zenith.%')->sole();
    expect($audit->action)->toBe('zenith.exercise.archived')->and($audit->metadata)->toBe([])
        ->and($audit->actor_user_id)->toBe($user->id)->and($audit->target_id)->toBe($exercise->id);
});

it('validates exercise fields on creation and update', function (array $changes, string $field) {
    $user = zenithUser();
    $exercise = customZenithExercise($user);
    loginZenith($this, $user);
    $base = ['name' => 'Ejercicio', 'muscle_code' => 'chest', 'equipment_code' => 'barbell'];
    $this->postJson('/api/v1/zenith/exercises', [...$base, ...$changes])->assertUnprocessable()->assertJsonValidationErrors($field);
    $this->patchJson('/api/v1/zenith/exercises/'.$exercise->id, $changes)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    [['name' => '   '], 'name'], [['name' => str_repeat('a', 101)], 'name'], [['name' => null], 'name'],
    [['muscle_code' => 'unknown'], 'muscle_code'], [['equipment_code' => 'unknown'], 'equipment_code'],
]);

it('rejects exercise names whose normalized form exceeds the column length', function () {
    $user = zenithUser();
    $exercise = customZenithExercise($user);
    loginZenith($this, $user);
    $tooLong = str_repeat('ß', 81);
    $this->postJson('/api/v1/zenith/exercises', ['name' => $tooLong, 'muscle_code' => 'chest', 'equipment_code' => 'barbell'])
        ->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->patchJson('/api/v1/zenith/exercises/'.$exercise->id, ['name' => $tooLong])
        ->assertUnprocessable()->assertJsonValidationErrors('name');
    expect($exercise->fresh()->name)->toBe('Ejercicio propio');
    $boundary = str_repeat('ß', 80);
    $created = $this->postJson('/api/v1/zenith/exercises', ['name' => $boundary, 'muscle_code' => 'chest', 'equipment_code' => 'barbell'])
        ->assertCreated()->json('data');
    expect(Exercise::query()->findOrFail($created['id'])->normalized_name)->toBe(str_repeat('SS', 80));
});

it('validates catalogue filters', function (string $query, string $field) {
    loginZenith($this, zenithUser());
    $this->getJson('/api/v1/zenith/exercises?'.$query)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    ['scope=other', 'scope'], ['status=other', 'status'], ['muscle=other-invalid', 'muscle'], ['equipment=unknown', 'equipment'],
    ['search='.str_repeat('a', 101), 'search'],
]);
