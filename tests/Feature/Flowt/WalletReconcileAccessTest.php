<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('exige sesión para cuadrar una cartera', function () {
    $this->postJson('/api/v1/flowt/wallets/00000000-0000-7000-8000-000000000001/reconcile')->assertUnauthorized();
});

it('exige acceso a Flowt para cuadrar una cartera', function () {
    $user = userWithoutFlowt();
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->postJson('/api/v1/flowt/wallets/00000000-0000-7000-8000-000000000001/reconcile')->assertForbidden();
});

it('trata carteras ajenas como inexistentes también para administradores', function (string $role) {
    $user = flowtUser(['role' => $role]);
    $other = flowtUser();
    $wallet = flowtWallet($other);
    $before = $wallet->fresh()->getAttributes();
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    foreach ([$wallet->id, (string) Str::uuid7(), 'invalid'] as $id) {
        $this->postJson('/api/v1/flowt/wallets/'.$id.'/reconcile', [])->assertNotFound();
    }
    expect($wallet->fresh()->getAttributes())->toEqual($before);
})->with(['user', 'admin']);
