<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

it('exige sesión en todos los endpoints del libro', function (string $method, string $path) {
    $this->json($method, '/api/v1/flowt/transactions'.$path)->assertUnauthorized();
})->with([
    ['GET', ''], ['POST', ''], ['GET', '/00000000-0000-7000-8000-000000000001'],
    ['PATCH', '/00000000-0000-7000-8000-000000000001'], ['POST', '/00000000-0000-7000-8000-000000000001/void'],
]);

it('exige acceso a Flowt en todos los endpoints del libro', function (string $method, string $path) {
    $user = userWithoutFlowt();
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->json($method, '/api/v1/flowt/transactions'.$path)->assertForbidden();
})->with([
    ['GET', ''], ['POST', ''], ['GET', '/00000000-0000-7000-8000-000000000001'],
    ['PATCH', '/00000000-0000-7000-8000-000000000001'], ['POST', '/00000000-0000-7000-8000-000000000001/void'],
]);

it('restringe el identificador de movimiento a UUID', function (string $method, string $suffix) {
    $user = flowtUser();
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->json($method, '/api/v1/flowt/transactions/not-a-uuid'.$suffix)->assertNotFound();
})->with([['GET', ''], ['PATCH', ''], ['POST', '/void']]);
