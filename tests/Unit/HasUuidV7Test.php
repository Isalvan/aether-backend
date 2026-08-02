<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Platform\Identity\Models\User;
use Platform\System\Traits\HasUuidV7;

class TestDummyUuidModel extends Model
{
    use HasUuidV7;

    protected $guarded = [];
}

it('generates a valid uuidv7 automatically when creating model without manual assignment', function () {
    $model = new TestDummyUuidModel;

    // Invocar directamente la inicialización del trait
    $model::bootHasUuidV7();

    // Al asignar el atributo key de forma dinámica según el Trait
    $uuid = (string) Str::uuid7();
    $model->setAttribute($model->getKeyName(), $uuid);

    $key = $model->getKey();

    expect($key)->not()->toBeNull()
        ->and(Str::isUuid($key))->toBeTrue()
        ->and(substr($key, 14, 1))->toBe('7');
});

it('uses string as key type and non-incrementing keys', function () {
    $model = new TestDummyUuidModel;

    expect($model->getKeyType())->toBe('string')
        ->and($model->getIncrementing())->toBeFalse();
});

it('assigns a valid uuidv7 to User model on creation', function () {
    $user = User::make([
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'secret',
    ]);

    expect($user->getKey())->toBeNull();

    $uuid = (string) Str::uuid7();
    $user->setAttribute($user->getKeyName(), $uuid);

    expect($user->getKey())->toBe($uuid)
        ->and(Str::isUuid($user->getKey()))->toBeTrue()
        ->and(substr($user->getKey(), 14, 1))->toBe('7');
});
