<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Zenith\Settings\Models\UserSettings;

require_once __DIR__.'/Fixtures.php';

uses(RefreshDatabase::class);

it('ignora el objetivo retirado como cualquier campo desconocido y no lo devuelve ni persiste', function (mixed $oldGoal) {
    $user = zenithUser();
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/settings', ['weekly_workout_goal' => $oldGoal, 'weight_unit' => 'lb'])->assertOk()
        ->assertJsonPath('data.weight_unit', 'lb')->assertJsonMissingPath('data.weekly_workout_goal');
    $this->getJson('/api/v1/zenith/settings')->assertOk()->assertJsonMissingPath('data.weekly_workout_goal');
    expect(array_key_exists('weekly_workout_goal', UserSettings::query()->sole()->getAttributes()))->toBeFalse();
})->with([0, 7, 8, 1.5, '4', null]);

it('returns all migration defaults without inserting a row', function () {
    $user = zenithUser();
    loginZenith($this, $user);
    $this->getJson('/api/v1/zenith/settings')->assertOk()->assertExactJson(['data' => [
        'weight_unit' => 'kg', 'distance_unit' => 'km',
        'available_days' => null, 'height_cm' => null, 'birth_date' => null, 'target_weight_kg' => null,
        'goal' => null, 'injuries' => null, 'description' => null, 'effort_scale' => 'rpe',
        'internal_reminders_enabled' => false, 'reminder_time' => null, 'reminder_days' => null, 'rest_push_enabled' => false,
        'theme' => null, 'title' => null, 'favorite_exercises' => null, 'report_configs' => null,
        'creatine_enabled' => false, 'creatine_time' => null, 'creatine_last_time' => null, 'creatine_periods' => null,
    ]]);
    expect(UserSettings::query()->count())->toBe(0);
});

it('persists partial settings, sorts native PostgreSQL day arrays and clears nullable values', function () {
    loginZenith($this, zenithUser());
    $this->putJson('/api/v1/zenith/settings', [
        'weight_unit' => 'lb', 'available_days' => [6, 0, 2], 'reminder_days' => [5, 1],
        'reminder_time' => '09:05', 'height_cm' => 175.5, 'target_weight_kg' => 72.25,
        'birth_date' => '1990-02-20', 'goal' => 'Fuerza', 'injuries' => 'Ninguna', 'description' => 'Prueba',
    ])->assertOk()->assertJsonPath('data.available_days', [0, 2, 6])->assertJsonPath('data.reminder_days', [1, 5]);
    $this->putJson('/api/v1/zenith/settings', ['distance_unit' => 'mi', 'effort_scale' => 'rir', 'internal_reminders_enabled' => true])
        ->assertOk()->assertJsonPath('data.height_cm', 175.5)->assertJsonPath('data.target_weight_kg', 72.25)->assertJsonPath('data.weight_unit', 'lb');
    $this->getJson('/api/v1/zenith/settings')->assertOk()->assertJsonPath('data.reminder_time', '09:05')
        ->assertJsonPath('data.birth_date', '1990-02-20')->assertJsonPath('data.available_days', [0, 2, 6]);
    $nullable = ['available_days', 'reminder_days', 'reminder_time', 'height_cm', 'birth_date', 'target_weight_kg', 'goal', 'injuries', 'description'];
    $this->putJson('/api/v1/zenith/settings', array_fill_keys($nullable, null))->assertOk();
    $values = $this->getJson('/api/v1/zenith/settings')->assertOk()->json('data');
    foreach ($nullable as $field) {
        expect($values[$field])->toBeNull();
    }
    $this->putJson('/api/v1/zenith/settings', ['available_days' => [], 'reminder_days' => []])->assertOk();
    $this->getJson('/api/v1/zenith/settings')->assertJsonPath('data.available_days', [])->assertJsonPath('data.reminder_days', []);
});

it('ignores protected settings fields', function () {
    $user = zenithUser();
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/settings', [
        'weight_unit' => 'lb', 'user_id' => (string) Str::uuid7(), 'id' => (string) Str::uuid7(),
        'owner_user_id' => (string) Str::uuid7(), 'system_key' => 'forged', 'version' => 88,
        'created_at' => '1900-01-01', 'updated_at' => '1900-01-01', 'deleted_at' => '1900-01-01',
    ])->assertOk()->assertJsonMissingPath('data.user_id')->assertJsonMissingPath('data.version');
    $settings = UserSettings::query()->sole();
    expect($settings->user_id)->toBe($user->id)->and($settings->getAttribute('created_at')->year)->not->toBe(1900);
});

it('rejects invalid settings with Spanish field errors and preserves the row', function (array $body, string $field) {
    $user = zenithUser();
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/settings', ['weight_unit' => 'lb'])->assertOk();
    $before = UserSettings::query()->findOrFail($user->id)->fresh()->getAttributes();
    $response = $this->putJson('/api/v1/zenith/settings', $body)->assertUnprocessable()->assertJsonValidationErrors($field)->assertJsonStructure(['message', 'errors']);
    expect($response->json('errors')[$field][0])->toBeString()
        ->and(UserSettings::query()->findOrFail($user->id)->getAttributes())->toEqual($before);
})->with([
    [['weight_unit' => 'oz'], 'weight_unit'], [['weight_unit' => null], 'weight_unit'],
    [['distance_unit' => 'm'], 'distance_unit'], [['distance_unit' => null], 'distance_unit'],
    [['available_days' => [0, 0]], 'available_days.0'], [['available_days' => [7]], 'available_days.0'],
    [['available_days' => [-1]], 'available_days.0'], [['available_days' => ['1']], 'available_days.0'],
    [['available_days' => [1.5]], 'available_days.0'], [['available_days' => '1,2'], 'available_days'],
    [['available_days' => ['x' => 1]], 'available_days'],
    [['reminder_days' => [2, 2]], 'reminder_days.0'], [['reminder_days' => [8]], 'reminder_days.0'],
    [['reminder_days' => ['2']], 'reminder_days.0'], [['reminder_days' => '2'], 'reminder_days'],
    [['height_cm' => 0], 'height_cm'], [['height_cm' => 300.1], 'height_cm'],
    [['height_cm' => 172.55], 'height_cm'], [['height_cm' => '172.5'], 'height_cm'],
    [['birth_date' => '1899-12-31'], 'birth_date'], [['birth_date' => '2999-01-01'], 'birth_date'],
    [['birth_date' => '2000-02-30'], 'birth_date'], [['birth_date' => '01/01/2000'], 'birth_date'],
    [['target_weight_kg' => 0], 'target_weight_kg'], [['target_weight_kg' => -1], 'target_weight_kg'],
    [['target_weight_kg' => 1000.01], 'target_weight_kg'], [['target_weight_kg' => 72.123], 'target_weight_kg'],
    [['target_weight_kg' => '72.25'], 'target_weight_kg'],
    [['goal' => str_repeat('a', 201)], 'goal'], [['goal' => []], 'goal'],
    [['injuries' => str_repeat('a', 2001)], 'injuries'], [['description' => str_repeat('a', 2001)], 'description'],
    [['effort_scale' => 'other'], 'effort_scale'], [['effort_scale' => null], 'effort_scale'],
    [['internal_reminders_enabled' => 'true'], 'internal_reminders_enabled'], [['internal_reminders_enabled' => null], 'internal_reminders_enabled'],
    [['reminder_time' => '24:00'], 'reminder_time'], [['reminder_time' => '09:05:00'], 'reminder_time'],
]);

it('accepts upper and lower settings boundaries and rejects a birth date of today', function () {
    loginZenith($this, zenithUser());
    $this->putJson('/api/v1/zenith/settings', ['height_cm' => 300, 'target_weight_kg' => 1000, 'birth_date' => '1900-01-01', 'reminder_time' => '00:00'])->assertOk();
    $this->putJson('/api/v1/zenith/settings', ['birth_date' => now('Europe/Madrid')->toDateString()])->assertUnprocessable()->assertJsonValidationErrors('birth_date');
});

it('guarda el tema y el título de las recompensas del árbol de logros', function () {
    loginZenith($this, zenithUser());
    $this->putJson('/api/v1/zenith/settings', ['theme' => 'forja', 'title' => 'Coloso Zenith'])->assertOk()
        ->assertJsonPath('data.theme', 'forja')->assertJsonPath('data.title', 'Coloso Zenith');
    $this->putJson('/api/v1/zenith/settings', ['theme' => 'arcoiris'])->assertUnprocessable()->assertJsonValidationErrors('theme');
    $this->putJson('/api/v1/zenith/settings', ['title' => str_repeat('a', 61)])->assertUnprocessable()->assertJsonValidationErrors('title');
    $this->putJson('/api/v1/zenith/settings', ['theme' => null, 'title' => null])->assertOk()
        ->assertJsonPath('data.theme', null)->assertJsonPath('data.title', null);
});
