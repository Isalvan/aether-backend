<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

it('exige sesión en todos los endpoints de suscripciones', function (string $method, string $path) {
    $this->json($method, '/api/v1/flowt/subscriptions'.$path)->assertUnauthorized();
})->with([
    ['GET', ''], ['POST', ''], ['GET', '/upcoming'], ['GET', '/00000000-0000-7000-8000-000000000001'],
    ['PATCH', '/00000000-0000-7000-8000-000000000001'], ['DELETE', '/00000000-0000-7000-8000-000000000001'],
]);

it('exige acceso a Flowt en todos los endpoints de suscripciones', function (string $method, string $path) {
    $user = userWithoutFlowt();
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->json($method, '/api/v1/flowt/subscriptions'.$path)->assertForbidden();
})->with([
    ['GET', ''], ['POST', ''], ['GET', '/upcoming'], ['GET', '/00000000-0000-7000-8000-000000000001'],
    ['PATCH', '/00000000-0000-7000-8000-000000000001'], ['DELETE', '/00000000-0000-7000-8000-000000000001'],
]);
