<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Zenith\Settings\Models\UserSettings;

require_once __DIR__.'/Fixtures.php';

uses(RefreshDatabase::class);

it('starts uninitialized, replaces the whole map and keeps it per account', function () {
    $user = zenithUser();
    loginZenith($this, $user);
    $this->getJson('/api/v1/zenith/achievements/seen')->assertOk()->assertExactJson(['data' => ['seen' => null]]);
    expect(UserSettings::query()->count())->toBe(0);
    $this->putJson('/api/v1/zenith/achievements/seen', ['seen' => (object) []])->assertOk()->assertExactJson(['data' => ['seen' => []]]);
    expect($this->getJson('/api/v1/zenith/achievements/seen')->assertOk()->getContent())->toBe('{"data":{"seen":{}}}');
    $this->putJson('/api/v1/zenith/achievements/seen', ['seen' => ['volumen' => 2, 'constancia' => 5]])->assertOk()
        ->assertExactJson(['data' => ['seen' => ['constancia' => 5, 'volumen' => 2]]]);
    $this->putJson('/api/v1/zenith/achievements/seen', ['seen' => ['fuerza_banca' => 1]])->assertOk();
    $this->getJson('/api/v1/zenith/achievements/seen')->assertExactJson(['data' => ['seen' => ['fuerza_banca' => 1]]]);
    // The map is not part of the settings document.
    $this->getJson('/api/v1/zenith/settings')->assertOk()->assertJsonMissingPath('data.achievements_seen');

    loginZenith($this, zenithUser());
    $this->getJson('/api/v1/zenith/achievements/seen')->assertExactJson(['data' => ['seen' => null]]);
});

it('rejects invalid seen maps', function (mixed $seen) {
    loginZenith($this, zenithUser());
    $this->putJson('/api/v1/zenith/achievements/seen', ['seen' => $seen])->assertUnprocessable()->assertJsonValidationErrors('seen');
    expect(UserSettings::query()->count())->toBe(0);
})->with([
    'missing' => [null],
    'list' => [[1, 2]],
    'zero level' => [['volumen' => 0]],
    'decimal level' => [['volumen' => 1.5]],
    'string level' => [['volumen' => '2']],
    'bad code' => [['Volumen Total' => 1]],
    'too many' => [array_fill_keys(array_map(fn (int $i): string => 'logro_'.$i, range(1, 501)), 1)],
]);

it('stores the rest timer push setting', function () {
    loginZenith($this, zenithUser());
    $this->getJson('/api/v1/zenith/settings')->assertJsonPath('data.rest_push_enabled', false);
    $this->putJson('/api/v1/zenith/settings', ['rest_push_enabled' => true])->assertOk()->assertJsonPath('data.rest_push_enabled', true);
    $this->putJson('/api/v1/zenith/settings', ['rest_push_enabled' => 'si'])->assertUnprocessable()->assertJsonValidationErrors('rest_push_enabled');
    $this->getJson('/api/v1/zenith/settings')->assertJsonPath('data.rest_push_enabled', true);
});
