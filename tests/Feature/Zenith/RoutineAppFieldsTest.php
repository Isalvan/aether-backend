<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Zenith\Exercises\Models\Exercise;

require_once __DIR__.'/Fixtures.php';

uses(RefreshDatabase::class);

it('keeps text targets, drop targets and the rest per set type of a routine', function () {
    loginZenith($this, zenithUser());
    $body = zenithDocument();
    $body['rest'] = ['W' => 60, 'R' => 120, 'F' => null];
    $body['slots'][0]['sets'][0]['entry'] = ['weight' => '12.25', 'reps' => '8-10', 'rpe' => '', 'target_rpe' => '4.5'];
    $body['slots'][0]['sets'][1] = ['set_type' => 'F', 'set_kind' => 'dropset', 'target_weight_kg' => 20,
        'drops' => [['weight' => '15', 'reps' => '8', 'target_rpe' => '9'], []]];
    $resource = $this->postJson('/api/v1/zenith/routines', $body)->assertCreated()
        ->assertJsonPath('data.rest', ['W' => 60, 'R' => 120])
        ->assertJsonPath('data.slots.0.sets.0.entry', ['weight' => '12.25', 'reps' => '8-10', 'rpe' => null, 'target_rpe' => '4.5'])
        ->assertJsonPath('data.slots.0.sets.1.planned_drops', 2)
        ->assertJsonPath('data.slots.0.sets.1.drops.0', ['weight' => '15', 'reps' => '8', 'rpe' => null, 'target_rpe' => '9'])
        ->assertJsonPath('data.slots.0.sets.1.drops.1', ['weight' => null, 'reps' => null, 'rpe' => null, 'target_rpe' => null])
        ->assertJsonPath('data.slots.1.sets.0.entry', null)->assertJsonPath('data.slots.1.sets.0.drops', null)->json('data');
    $this->getJson('/api/v1/zenith/routines/'.$resource['id'])->assertExactJson(['data' => $resource]);

    // A full replacement without rest or entries clears them, like the rest of the document.
    $replacement = zenithReplacement($resource);
    unset($replacement['rest']);
    foreach ($replacement['slots'] as &$slot) {
        foreach ($slot['sets'] as &$set) {
            unset($set['entry'], $set['drops']);
        }
    }
    unset($slot, $set);
    $this->putJson('/api/v1/zenith/routines/'.$resource['id'], $replacement)->assertOk()->assertJsonPath('data.rest', null)
        ->assertJsonPath('data.slots.0.sets.0.entry', null)->assertJsonPath('data.slots.0.sets.1.drops', null)
        ->assertJsonPath('data.slots.0.sets.1.planned_drops', 2);
    $copy = $this->postJson('/api/v1/zenith/routines', $body)->assertCreated()->json('data.id');
    $this->postJson('/api/v1/zenith/routines/'.$copy.'/duplicate')->assertCreated()->assertJsonPath('data.rest', ['W' => 60, 'R' => 120])
        ->assertJsonPath('data.slots.0.sets.1.drops.0.weight', '15');
});

it('validates entries, drops and rest', function (array $set, string $field, ?array $rest = null) {
    loginZenith($this, zenithUser());
    $body = zenithDocument();
    $body['slots'][0]['sets'][1] = $set;
    if ($rest !== null) {
        $body['rest'] = $rest;
    }
    $this->postJson('/api/v1/zenith/routines', $body)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    [['entry' => ['reps' => str_repeat('1', 21)]], 'slots.0.sets.1.entry.reps'],
    [['entry' => ['reps' => 8]], 'slots.0.sets.1.entry.reps'],
    [['entry' => ['other' => '1']], 'slots.0.sets.1.entry'],
    [['set_kind' => 'normal', 'drops' => [[]]], 'slots.0.sets.1.drops'],
    [['set_kind' => 'dropset', 'planned_drops' => 1, 'drops' => [[], []]], 'slots.0.sets.1.planned_drops'],
    [['set_kind' => 'dropset', 'drops' => array_fill(0, 15, [])], 'slots.0.sets.1.drops'],
    [[], 'rest.R', ['R' => 10]],
    [[], 'rest.W', ['W' => 601]],
    [[], 'rest', ['X' => 60]],
]);

it('admits a main exercise and ten alternatives per slot', function () {
    loginZenith($this, zenithUser());
    $ids = Exercise::query()->whereNull('owner_user_id')->orderBy('system_key')->limit(12)->pluck('id')->all();
    $body = zenithDocument();
    $body['slots'][0]['options'] = array_slice($ids, 0, 11);
    $this->postJson('/api/v1/zenith/routines', $body)->assertCreated()->assertJsonCount(11, 'data.slots.0.options');
    $body['slots'][0]['options'] = $ids;
    $this->postJson('/api/v1/zenith/routines', $body)->assertUnprocessable()->assertJsonValidationErrors('slots.0.options');
});

it('stores the rest per set type of a custom exercise', function () {
    loginZenith($this, zenithUser());
    $id = $this->postJson('/api/v1/zenith/exercises', ['name' => 'Remo propio', 'muscle_code' => 'back', 'equipment_code' => 'cable', 'rest' => ['R' => 90]])
        ->assertCreated()->assertJsonPath('data.rest', ['R' => 90])->json('data.id');
    $this->patchJson('/api/v1/zenith/exercises/'.$id, ['name' => 'Remo propio 2'])->assertOk()->assertJsonPath('data.rest', ['R' => 90]);
    $this->patchJson('/api/v1/zenith/exercises/'.$id, ['rest' => ['W' => 30, 'F' => 200]])->assertOk()->assertJsonPath('data.rest', ['W' => 30, 'F' => 200]);
    $this->patchJson('/api/v1/zenith/exercises/'.$id, ['rest' => null])->assertOk()->assertJsonPath('data.rest', null);
    $this->patchJson('/api/v1/zenith/exercises/'.$id, ['rest' => ['R' => 5]])->assertUnprocessable()->assertJsonValidationErrors('rest.R');
});
