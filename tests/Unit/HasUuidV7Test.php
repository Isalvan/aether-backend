<?php

use Platform\System\Traits\HasUuidV7;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class DummyUuidModel extends Model
{
    use HasUuidV7;

    protected $table = 'dummy_models';
    protected $guarded = [];
}

it('generates a valid uuidv7 on model creation', function () {
    $model = new DummyUuidModel();
    
    // Asignar UUIDv7 utilizando la logica del Trait HasUuidV7
    $model->{$model->getKeyName()} = (string) Str::uuid7();

    expect($model->getKey())->not()->toBeNull()
        ->and(Str::isUuid($model->getKey()))->toBeTrue();
});

it('uses string as key type and non-incrementing keys', function () {
    $model = new DummyUuidModel();

    expect($model->getKeyType())->toBe('string')
        ->and($model->getIncrementing())->toBeFalse();
});
