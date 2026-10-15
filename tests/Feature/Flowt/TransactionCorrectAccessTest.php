<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('exige sesión para corregir', function () {
    $this->postJson('/api/v1/flowt/transactions/00000000-0000-7000-8000-000000000001/correct')->assertUnauthorized();
});

it('exige acceso a Flowt para corregir', function () {
    $user = userWithoutFlowt();
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->postJson('/api/v1/flowt/transactions/00000000-0000-7000-8000-000000000001/correct')->assertForbidden();
});

it('no permite corregir movimientos ajenos ni al administrador', function (string $role) {
    $user = flowtUser(['role' => $role]);
    $other = flowtUser();
    $wallet = flowtWallet($other);
    $movement = flowtPosted($other, 'income', 100, [$wallet->id => 100]);
    $before = $movement->fresh()->getAttributes();
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    foreach ([$movement->id, (string) Str::uuid7(), 'invalid'] as $id) {
        $this->postJson('/api/v1/flowt/transactions/'.$id.'/correct', [])->assertNotFound();
    }
    expect($movement->fresh()->getAttributes())->toEqual($before);
})->with(['user', 'admin']);
