<?php

use Database\Factories\ApplicationFactory;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

beforeEach(function () {
    $user = UserFactory::new()->create();
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
});

it('calcula hub_card_url desde la ficha del catálogo o la ruta de la app', function (string $key, array $config, ?string $expected) {
    ApplicationFactory::new()->everyone()->create(['key' => $key, 'public_config' => (object) $config]);

    $this->getJson('/api/v1/applications')->assertOk()->assertJsonPath('data.0.hub_card_url', $expected);
})->with([
    'ruta de flowt' => ['flowt', [], '/api/v1/flowt/hub-card'],
    'ruta de zenith' => ['zenith', [], '/api/v1/zenith/hub-card'],
    'externa con URL' => ['percha', ['hub_card_url' => 'https://percha.example.test/api/hub-card'], 'https://percha.example.test/api/hub-card'],
    'http' => ['percha', ['hub_card_url' => 'http://localhost:8000/hub-card'], 'http://localhost:8000/hub-card'],
    'la ficha gana a la ruta' => ['flowt', ['hub_card_url' => 'https://otra.example.test/card'], 'https://otra.example.test/card'],
    'ni ficha ni ruta' => ['percha', [], null],
    'javascript' => ['percha', ['hub_card_url' => 'javascript:alert(1)'], null],
    'otro esquema' => ['percha', ['hub_card_url' => 'ftp://percha.example.test/card'], null],
    'relativa' => ['percha', ['hub_card_url' => '/api/hub-card'], null],
    'no es texto' => ['percha', ['hub_card_url' => ['https://percha.example.test']], null],
    'inválida con ruta' => ['flowt', ['hub_card_url' => 'no es una url'], '/api/v1/flowt/hub-card'],
]);
