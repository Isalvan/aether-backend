<?php

use Database\Factories\ApplicationFactory;
use Database\Factories\UserApplicationFactory;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Platform\Applications\ApplicationAccess;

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

it('ver el cuadro de una app en el Hub no cuenta como haber entrado en ella', function (string $key, string $path) {
    $user = UserFactory::new()->create();
    $application = ApplicationFactory::new()->everyone()->create(['key' => $key]);
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);

    $this->getJson("/api/v1/$key/hub-card")->assertOk();
    expect(app(ApplicationAccess::class)->isInUse($user, $application))->toBeFalse();

    $this->getJson("/api/v1/$key/$path")->assertOk();
    expect(app(ApplicationAccess::class)->isInUse($user, $application))->toBeTrue();
})->with([['flowt', 'overview'], ['zenith', 'plan']]);

it('AETHER-ACCESO-3: a quien se le quita una app ni le sale en el Hub ni le llega su cuadro', function (string $key) {
    $user = UserFactory::new()->create();
    $application = ApplicationFactory::new()->everyone()->create(['key' => $key]);
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->getJson('/api/v1/applications')->assertJsonPath('data.0.hub_card_url', "/api/v1/$key/hub-card");

    UserApplicationFactory::new()->create(['user_id' => $user->id, 'application_id' => $application->id, 'blocked_at' => now()]);

    $this->getJson('/api/v1/applications')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/$key/hub-card")->assertForbidden();
})->with(['flowt', 'zenith']);
