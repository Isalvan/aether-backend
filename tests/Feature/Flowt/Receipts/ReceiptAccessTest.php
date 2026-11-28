<?php

use Flowt\Receipts\Models\Receipt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

$endpoints = [
    ['POST', '/api/v1/flowt/receipts/split'],
    ['GET', '/api/v1/flowt/transactions/00000000-0000-7000-8000-000000000001/receipt'],
    ['PUT', '/api/v1/flowt/transactions/00000000-0000-7000-8000-000000000001/receipt'],
    ['DELETE', '/api/v1/flowt/transactions/00000000-0000-7000-8000-000000000001/receipt'],
    ['GET', '/api/v1/flowt/transactions/00000000-0000-7000-8000-000000000001/receipt/payments'],
];

it('exige sesión en todos los endpoints de tickets', function (string $method, string $path) {
    $this->json($method, $path)->assertUnauthorized();
})->with($endpoints);

it('exige acceso a Flowt en todos los endpoints de tickets', function (string $method, string $path) {
    $user = userWithoutFlowt();
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->json($method, $path)->assertForbidden();
})->with($endpoints);

it('no deja ver, guardar ni borrar el ticket de un gasto ajeno', function () {
    $owner = flowtUser();
    $wallet = flowtWallet($owner);
    $expense = flowtPosted($owner, 'expense', 1000, [$wallet->id => -1000]);
    Receipt::query()->create(['user_id' => $owner->id, 'transaction_id' => $expense->id, 'merchant' => 'Tienda', 'lines' => [['description' => 'x', 'quantity' => 1, 'amount_minor' => 1000, 'people' => []]]]);

    $intruder = flowtUser();
    Auth::forgetGuards();
    $this->actingAs($intruder, 'web')->withSession(['session_version' => $intruder->session_version]);
    $url = '/api/v1/flowt/transactions/'.$expense->id.'/receipt';
    $this->getJson($url)->assertNotFound();
    $this->putJson($url, ['merchant' => 'Robo', 'lines' => [['description' => 'x', 'amount_minor' => 1]]])->assertNotFound();
    $this->deleteJson($url)->assertNotFound();

    expect(Receipt::query()->sole()->merchant)->toBe('Tienda');
});

it('restringe el identificador de movimiento a UUID', function (string $method) {
    $user = flowtUser();
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->json($method, '/api/v1/flowt/transactions/not-a-uuid/receipt')->assertNotFound();
})->with(['GET', 'PUT', 'DELETE']);
