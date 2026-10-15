<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

it('exige sesión para subsanar y saldar', function (string $suffix) {
    $this->postJson('/api/v1/flowt/wallets/00000000-0000-7000-8000-000000000001/'.$suffix)->assertUnauthorized();
})->with(['top-up', 'debt/settle']);

it('deniega subsanar y saldar sin acceso a Flowt', function (string $suffix) {
    $user = userWithoutFlowt();
    $wallet = flowtWallet($user);
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->postJson('/api/v1/flowt/wallets/'.$wallet->id.'/'.$suffix)->assertForbidden();
})->with(['top-up', 'debt/settle']);
