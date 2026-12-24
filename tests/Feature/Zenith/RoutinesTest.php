<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Audit\Models\AuditEntry;
use Zenith\Exercises\Models\Exercise;
use Zenith\Routines\Models\Routine;
use Zenith\Routines\Models\RoutineSet;
use Zenith\Routines\Models\RoutineSlot;
use Zenith\Routines\Models\RoutineSlotOption;

require_once __DIR__.'/Fixtures.php';

uses(RefreshDatabase::class);

it('round trips the complete document with defaults, contiguous positions and numeric targets', function () {
    loginZenith($this, zenithUser());
    $body = zenithDocument();
    $resource = $this->postJson('/api/v1/zenith/routines', $body)->assertCreated()
        ->assertJsonPath('data.version', 1)->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.slots.0.position', 0)->assertJsonPath('data.slots.1.position', 1)
        ->assertJsonPath('data.slots.0.sets.0.position', 0)->assertJsonPath('data.slots.0.sets.1.position', 1)
        ->assertJsonPath('data.slots.0.sets.0.target_weight_kg', 12.25)
        ->assertJsonPath('data.slots.1.sets.0.set_type', 'R')->assertJsonPath('data.slots.1.sets.0.set_kind', 'normal')
        ->assertJsonPath('data.slots.1.sets.0.planned_drops', 0)->assertJsonPath('data.slots.1.sets.0.target_weight_kg', null)->json('data');
    $this->getJson('/api/v1/zenith/routines/'.$resource['id'])->assertOk()->assertExactJson(['data' => $resource]);
    $this->getJson('/api/v1/zenith/routines')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.slots_count', 2)->assertJsonPath('data.0.sets_count', 3)->assertJsonMissingPath('data.0.slots');
    $saved = $this->putJson('/api/v1/zenith/routines/'.$resource['id'], zenithReplacement($resource))->assertOk()->assertJsonPath('data.version', 2)->json('data');
    expect(array_column($saved['slots'], 'position'))->toBe([0, 1])
        ->and(array_column($saved['slots'][0]['sets'], 'position'))->toBe([0, 1]);
});

it('reorders slots and sets while retaining ids and replaces options', function () {
    loginZenith($this, zenithUser());
    $resource = $this->postJson('/api/v1/zenith/routines', zenithDocument())->assertCreated()->json('data');
    $body = zenithReplacement($resource);
    $body['slots'] = array_reverse($body['slots']);
    $body['slots'][1]['sets'] = array_reverse($body['slots'][1]['sets']);
    $saved = $this->putJson('/api/v1/zenith/routines/'.$resource['id'], $body)->assertOk()->json('data');
    expect(array_column($saved['slots'], 'id'))->toBe(array_reverse(array_column($resource['slots'], 'id')))
        ->and(array_column($saved['slots'][1]['sets'], 'id'))->toBe(array_reverse(array_column($resource['slots'][0]['sets'], 'id')))
        ->and(array_column($saved['slots'], 'position'))->toBe([0, 1])
        ->and(array_column($saved['slots'][1]['sets'], 'position'))->toBe([0, 1])
        ->and($saved['slots'][0]['options'][0]['id'])->not->toBe($resource['slots'][1]['options'][0]['id']);
});

it('creates and deletes in the same replacement and can move a set between slots of the same routine', function () {
    loginZenith($this, zenithUser());
    $resource = $this->postJson('/api/v1/zenith/routines', zenithDocument())->assertCreated()->json('data');
    $body = zenithReplacement($resource);
    $removedSlot = $body['slots'][0]['id'];
    $removedSet = $body['slots'][0]['sets'][0]['id'];
    $movedSet = $body['slots'][0]['sets'][1];
    $body['slots'] = [$body['slots'][1], ['options' => $body['slots'][0]['options'], 'sets' => [$movedSet, ['target_reps' => 12]]]];
    $saved = $this->putJson('/api/v1/zenith/routines/'.$resource['id'], $body)->assertOk()->json('data');
    expect(RoutineSlot::query()->find($removedSlot))->toBeNull()->and(RoutineSet::query()->find($removedSet))->toBeNull()
        ->and($saved['slots'][1]['sets'][0]['id'])->toBe($movedSet['id'])
        ->and($saved['slots'][1]['sets'][1]['target_reps'])->toBe(12)
        ->and(array_column($saved['slots'][1]['sets'], 'position'))->toBe([0, 1]);
    $this->putJson('/api/v1/zenith/routines/'.$resource['id'], ['name' => 'Vacía', 'version' => 2, 'slots' => []])->assertOk()->assertJsonCount(0, 'data.slots')->assertJsonPath('data.notes', null);
    expect(RoutineSlot::query()->count())->toBe(0)->and(RoutineSet::query()->count())->toBe(0)->and(RoutineSlotOption::query()->count())->toBe(0);
});

it('rejects stale versions without changing any routine document rows', function () {
    $user = zenithUser();
    $routine = fixtureZenithRoutine($user);
    loginZenith($this, $user);
    $before = $routine->fresh()->getAttributes();
    $resource = $this->getJson('/api/v1/zenith/routines/'.$routine->id)->assertOk()->json('data');
    $body = zenithReplacement($resource);
    $body['version'] = 0;
    $body['name'] = 'No guardar';
    $body['slots'] = [];
    $this->putJson('/api/v1/zenith/routines/'.$routine->id, $body)->assertConflict()->assertJsonPath('data.current_version', 1)->assertJsonStructure(['message', 'data' => ['current_version']]);
    expect($routine->fresh()->getAttributes())->toEqual($before);
    $this->getJson('/api/v1/zenith/routines/'.$routine->id)->assertExactJson(['data' => $resource]);
});

it('permits an archived exercise only in the same existing slot and preserves it on duplication', function () {
    $user = zenithUser();
    $exercise = customZenithExercise($user);
    $routine = fixtureZenithRoutine($user, ['name' => 'Una', 'slots' => [zenithDocument($exercise->id)['slots'][0]]]);
    loginZenith($this, $user);
    $this->deleteJson('/api/v1/zenith/exercises/'.$exercise->id)->assertOk();
    $resource = $this->getJson('/api/v1/zenith/routines/'.$routine->id)->assertOk()->json('data');
    $this->putJson('/api/v1/zenith/routines/'.$routine->id, zenithReplacement($resource))->assertOk()->assertJsonPath('data.version', 2);
    $newBody = zenithDocument($exercise->id);
    $this->postJson('/api/v1/zenith/routines', $newBody)->assertUnprocessable()->assertJsonValidationErrors('slots.0.options.0');
    $body = zenithReplacement($resource);
    $body['version'] = 2;
    unset($body['slots'][0]['id']);
    $this->putJson('/api/v1/zenith/routines/'.$routine->id, $body)->assertUnprocessable()->assertJsonValidationErrors('slots.0.options.0');
    $this->postJson('/api/v1/zenith/routines/'.$routine->id.'/duplicate')->assertCreated()->assertJsonPath('data.slots.0.options.0.exercise.is_active', false);
});

it('returns identical errors for foreign and nonexistent slot or set ids', function (string $kind) {
    $user = zenithUser();
    $routine = fixtureZenithRoutine($user);
    $other = fixtureZenithRoutine(zenithUser());
    $sameAccountOther = fixtureZenithRoutine($user);
    loginZenith($this, $user);
    $resource = $this->getJson('/api/v1/zenith/routines/'.$routine->id)->assertOk()->json('data');
    $body = zenithReplacement($resource);
    $field = $kind === 'slot' ? 'slots.0.id' : 'slots.0.sets.0.id';
    $foreignId = $kind === 'slot' ? $other->slots[0]->id : $other->slots[0]->sets[0]->id;
    data_set($body, $field, $foreignId);
    $error = $this->putJson('/api/v1/zenith/routines/'.$routine->id, $body)->assertUnprocessable()->assertJsonValidationErrors($field)->json();
    data_set($body, $field, (string) Str::uuid7());
    $missing = $this->putJson('/api/v1/zenith/routines/'.$routine->id, $body)->assertUnprocessable()->assertJsonValidationErrors($field)->json();
    expect($error)->toEqual($missing);
    data_set($body, $field, $kind === 'slot' ? $sameAccountOther->slots[0]->id : $sameAccountOther->slots[0]->sets[0]->id);
    $sameAccount = $this->putJson('/api/v1/zenith/routines/'.$routine->id, $body)->assertUnprocessable()->json();
    expect($sameAccount)->toEqual($missing);
    $this->getJson('/api/v1/zenith/routines/'.$routine->id)->assertExactJson(['data' => $resource]);
})->with(['slot', 'set']);

it('archives without changing version, duplicates all children with fresh ids and applies the account limit', function () {
    $user = zenithUser();
    $routine = fixtureZenithRoutine($user);
    loginZenith($this, $user);
    $this->patchJson('/api/v1/zenith/routines/'.$routine->id, ['is_active' => false, 'version' => 99, 'name' => 'Ignorar'])->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.name', $routine->name);
    $this->getJson('/api/v1/zenith/routines')->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/zenith/routines?status=archived')->assertJsonCount(1, 'data');
    $copy = $this->postJson('/api/v1/zenith/routines/'.$routine->id.'/duplicate')->assertCreated()->assertJsonPath('data.name', $routine->name.' (copia)')->assertJsonPath('data.is_active', true)->assertJsonPath('data.version', 1)->json('data');
    expect($copy['id'])->not->toBe($routine->id)->and($copy['slots'][0]['id'])->not->toBe($routine->slots[0]->id)
        ->and($copy['slots'][0]['sets'][0]['id'])->not->toBe($routine->slots[0]->sets[0]->id)
        ->and($copy['slots'][0]['options'][0]['id'])->not->toBe($routine->slots[0]->options[0]->id)
        ->and($copy['slots'][0]['sets'][0]['target_weight_kg'])->toBe(12.25);
    config(['zenith.max_routines' => 2]);
    $this->postJson('/api/v1/zenith/routines/'.$routine->id.'/duplicate')->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson('/api/v1/zenith/routines', ['name' => 'Tercera', 'slots' => []])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->deleteJson('/api/v1/zenith/routines/'.$routine->id)->assertNoContent();
    $this->postJson('/api/v1/zenith/routines', ['name' => 'Nueva', 'slots' => []])->assertCreated();
    $this->getJson('/api/v1/zenith/routines/'.$routine->id)->assertNotFound();
    $actions = AuditEntry::query()->where('action', 'like', 'zenith.routine.%')->pluck('action')->all();
    // Varias entradas comparten segundo: se comprueban las acciones registradas, no su orden.
    expect($actions)->toEqualCanonicalizing(['zenith.routine.created', 'zenith.routine.created', 'zenith.routine.deleted', 'zenith.routine.created']);
});

it('truncates duplicate names to 160 Unicode characters', function () {
    $user = zenithUser();
    $routine = fixtureZenithRoutine($user, ['name' => str_repeat('á', 158), 'slots' => []]);
    loginZenith($this, $user);
    $name = $this->postJson('/api/v1/zenith/routines/'.$routine->id.'/duplicate')->assertCreated()->json('data.name');
    expect($name)->toBe(mb_substr($routine->name.' (copia)', 0, 160))->and(mb_strlen($name))->toBe(160);
});

it('ignores protected fields throughout routine documents', function () {
    $user = zenithUser();
    loginZenith($this, $user);
    $body = zenithDocument();
    $id = (string) Str::uuid7();
    // `id` en el alta es el id que genera la app (ClientKeysTest); aquí solo se prueban los demás campos protegidos.
    $body = [...$body, 'id' => (string) Str::uuid7()];
    $protected = ['user_id' => $id, 'owner_user_id' => $id, 'system_key' => 'forged', 'version' => 50, 'created_at' => '1900-01-01', 'updated_at' => '1900-01-01', 'deleted_at' => '1900-01-01'];
    $body = [...$body, ...$protected, 'is_active' => false];
    $body['slots'][0] += [...$protected, 'id' => $id, 'routine_id' => $id, 'position' => 42];
    $body['slots'][0]['sets'][0] += [...$protected, 'id' => $id, 'routine_slot_id' => $id, 'position' => 42];
    $resource = $this->postJson('/api/v1/zenith/routines', $body)->assertCreated()->assertJsonPath('data.version', 1)->assertJsonPath('data.is_active', true)->assertJsonPath('data.slots.0.position', 0)->assertJsonPath('data.slots.0.sets.0.position', 0)->json('data');
    expect($resource['id'])->not->toBe($id)->and($resource['slots'][0]['id'])->not->toBe($id)
        ->and($resource['slots'][0]['sets'][0]['id'])->not->toBe($id)
        ->and(Routine::query()->findOrFail($resource['id'])->user_id)->toBe($user->id);
    $replacement = zenithReplacement($resource);
    $replacement += ['user_id' => $id, 'is_active' => false, 'deleted_at' => '1900-01-01'];
    $this->putJson('/api/v1/zenith/routines/'.$resource['id'], $replacement)->assertOk()->assertJsonPath('data.is_active', true)->assertJsonPath('data.version', 2);
});

it('keeps routine query counts bounded as documents and lists grow', function () {
    $user = zenithUser();
    $small = fixtureZenithRoutine($user, ['name' => 'A', 'slots' => [zenithDocument()['slots'][0]]]);
    $large = fixtureZenithRoutine($user, ['name' => 'B', 'slots' => array_fill(0, 10, zenithDocument()['slots'][0])]);
    loginZenith($this, $user);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $this->getJson('/api/v1/zenith/routines')->assertOk()->assertJsonCount(2, 'data');
    $listCount = count(array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'zenith_routine')));
    expect($listCount)->toBe(1);
    foreach ([$small, $large] as $routine) {
        DB::flushQueryLog();
        $this->getJson('/api/v1/zenith/routines/'.$routine->id)->assertOk();
        $count = count(array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'zenith_routine') || str_contains($query['query'], 'zenith_exercises')));
        expect($count)->toBe(5);
    }
    DB::disableQueryLog();
});

it('validates routine limits using configuration', function (string $configKey, int $limit, string $field) {
    loginZenith($this, zenithUser());
    config(['zenith.'.$configKey => $limit]);
    $body = zenithDocument();
    if ($configKey === 'max_options_per_slot') {
        $body['slots'][0]['options'][] = Exercise::query()->where('system_key', 'squat')->sole()->id;
    }
    $this->postJson('/api/v1/zenith/routines', $body)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    ['max_slots_per_routine', 1, 'slots'], ['max_sets_per_slot', 1, 'slots.0.sets'],
    ['max_options_per_slot', 1, 'slots.0.options'], ['max_drops_per_set', 1, 'slots.0.sets.1.planned_drops'],
]);

it('validates each planned set field and cross field constraint', function (array $set, string $field) {
    loginZenith($this, zenithUser());
    $body = ['name' => 'Prueba', 'slots' => [['options' => zenithDocument()['slots'][0]['options'], 'sets' => [$set]]]];
    $this->postJson('/api/v1/zenith/routines', $body)->assertUnprocessable()->assertJsonValidationErrors('slots.0.sets.0.'.$field);
})->with([
    [['set_type' => 'X'], 'set_type'], [['set_kind' => 'other'], 'set_kind'],
    [['planned_drops' => 1], 'planned_drops'], [['planned_drops' => -1], 'planned_drops'],
    [['set_kind' => 'dropset', 'set_type' => 'W'], 'set_type'], [['set_kind' => 'dropset', 'planned_drops' => 15], 'planned_drops'],
    [['target_weight_kg' => -1], 'target_weight_kg'], [['target_weight_kg' => 0.001], 'target_weight_kg'],
    [['target_weight_kg' => '12.25'], 'target_weight_kg'], [['target_weight_kg' => 100000], 'target_weight_kg'],
    [['target_reps' => 0], 'target_reps'], [['target_reps' => 1.5], 'target_reps'], [['target_reps' => 32768], 'target_reps'],
    [['target_rpe' => 0.9], 'target_rpe'], [['target_rpe' => 10.1], 'target_rpe'], [['target_rpe' => 4.55], 'target_rpe'],
    [['rest_seconds' => -1], 'rest_seconds'], [['rest_seconds' => 3601], 'rest_seconds'], [['rest_seconds' => 2.5], 'rest_seconds'],
]);

it('validates routine structure, required version and duplicate options and child ids', function () {
    $user = zenithUser();
    $routine = fixtureZenithRoutine($user);
    loginZenith($this, $user);
    $this->postJson('/api/v1/zenith/routines', ['name' => 'Prueba'])->assertUnprocessable()->assertJsonValidationErrors('slots');
    $this->postJson('/api/v1/zenith/routines', ['name' => str_repeat('a', 161), 'slots' => []])->assertUnprocessable()->assertJsonValidationErrors('name');
    $body = zenithDocument();
    $body['slots'][0]['options'] = [];
    $this->postJson('/api/v1/zenith/routines', $body)->assertUnprocessable()->assertJsonValidationErrors('slots.0.options');
    $body = zenithDocument();
    $body['slots'][0]['options'][] = $body['slots'][0]['options'][0];
    $this->postJson('/api/v1/zenith/routines', $body)->assertUnprocessable()->assertJsonValidationErrors('slots.0.options.1');
    $resource = $this->getJson('/api/v1/zenith/routines/'.$routine->id)->json('data');
    $body = zenithReplacement($resource);
    unset($body['version']);
    $this->putJson('/api/v1/zenith/routines/'.$routine->id, $body)->assertUnprocessable()->assertJsonValidationErrors('version');
    $body = zenithReplacement($resource);
    $body['slots'][1]['id'] = $body['slots'][0]['id'];
    $this->putJson('/api/v1/zenith/routines/'.$routine->id, $body)->assertUnprocessable()->assertJsonValidationErrors('slots.0.id');
    $body = zenithReplacement($resource);
    $body['slots'][0]['sets'][1]['id'] = $body['slots'][0]['sets'][0]['id'];
    $this->putJson('/api/v1/zenith/routines/'.$routine->id, $body)->assertUnprocessable()->assertJsonValidationErrors('slots.0.sets.0.id');
});

it('lists complete routine documents with include=slots', function () {
    $user = zenithUser();
    loginZenith($this, $user);
    $first = $this->postJson('/api/v1/zenith/routines', [...zenithDocument(), 'name' => 'B rutina'])->assertCreated()->json('data');
    $second = $this->postJson('/api/v1/zenith/routines', [...zenithDocument(), 'name' => 'A rutina'])->assertCreated()->json('data');
    $list = $this->getJson('/api/v1/zenith/routines?include=slots')->assertOk()->json('data');
    expect($list)->toEqual([
        $this->getJson('/api/v1/zenith/routines/'.$second['id'])->json('data'),
        $this->getJson('/api/v1/zenith/routines/'.$first['id'])->json('data'),
    ])->and($list[0])->not->toHaveKey('slots_count');
    $this->getJson('/api/v1/zenith/routines?include=sets')->assertUnprocessable()->assertJsonValidationErrors('include');
});
