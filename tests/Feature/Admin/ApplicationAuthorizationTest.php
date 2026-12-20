<?php

use Database\Factories\ApplicationFactory;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

dataset('admin application endpoints', [
    ['GET', '/api/v1/admin/applications'],
    ['POST', '/api/v1/admin/applications'],
    ['GET', '/api/v1/admin/applications/{application}'],
    ['PATCH', '/api/v1/admin/applications/{application}'],
    ['POST', '/api/v1/admin/applications/{application}/images/icon'],
    ['DELETE', '/api/v1/admin/applications/{application}/images/icon'],
    ['POST', '/api/v1/admin/applications/{application}/images/background'],
    ['DELETE', '/api/v1/admin/applications/{application}/images/background'],
    ['GET', '/api/v1/admin/applications/{application}/users'],
    ['PUT', '/api/v1/admin/applications/{application}/users/{user}'],
    ['DELETE', '/api/v1/admin/applications/{application}/users/{user}'],
    ['GET', '/api/v1/admin/users/{user}/applications'],
]);

it('requires authentication on every administrative application endpoint', function (string $method, string $uri) {
    $application = ApplicationFactory::new()->create();
    $user = UserFactory::new()->create();
    $uri = str_replace(['{application}', '{user}'], [$application->id, $user->id], $uri);
    $this->json($method, $uri)->assertUnauthorized()->assertJsonStructure(['message']);
})->with('admin application endpoints');

it('requires the administrator permission on every administrative application endpoint', function (string $method, string $uri) {
    $application = ApplicationFactory::new()->create();
    $user = UserFactory::new()->create();
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $uri = str_replace(['{application}', '{user}'], [$application->id, $user->id], $uri);
    $this->json($method, $uri)->assertForbidden()->assertJsonStructure(['message']);
})->with('admin application endpoints');
