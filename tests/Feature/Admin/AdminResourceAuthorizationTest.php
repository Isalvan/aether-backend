<?php

use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

dataset('invitation and audit endpoints', [
    ['GET', '/api/v1/admin/invitations'],
    ['POST', '/api/v1/admin/invitations'],
    ['DELETE', '/api/v1/admin/invitations/019a0000-0000-7000-8000-000000000001'],
    ['GET', '/api/v1/admin/audit'],
    ['GET', '/api/v1/admin/audit/019a0000-0000-7000-8000-000000000001'],
]);

it('requires authentication on every invitation and audit endpoint', function (string $method, string $uri) {
    $this->json($method, $uri)->assertUnauthorized()->assertJsonStructure(['message']);
})->with('invitation and audit endpoints');

it('requires the administrator role on every invitation and audit endpoint', function (string $method, string $uri) {
    $user = UserFactory::new()->create();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->json($method, $uri)->assertForbidden()->assertJsonStructure(['message']);
})->with('invitation and audit endpoints');
