<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

it('reorders every active wallet and returns the ordered list', function () {
    $user = flowtUser();
    $first = flowtWallet($user, ['sort_order' => 0]);
    $second = flowtWallet($user, ['sort_order' => 1]);
    $archived = flowtWallet($user, ['sort_order' => 9, 'is_active' => false]);
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->putJson('/api/v1/flowt/wallets/order', ['wallet_ids' => [$second->id, $first->id]])->assertOk()
        ->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $second->id)->assertJsonPath('data.0.sort_order', 0)
        ->assertJsonPath('data.1.id', $first->id)->assertJsonPath('data.1.sort_order', 1);
    expect($first->fresh()->sort_order)->toBe(1)->and($second->fresh()->sort_order)->toBe(0)->and($archived->fresh()->sort_order)->toBe(9);
});

it('rejects invalid order lists atomically', function (string $case) {
    $user = flowtUser();
    $first = flowtWallet($user, ['sort_order' => 0]);
    $second = flowtWallet($user, ['sort_order' => 1]);
    $archived = flowtWallet($user, ['is_active' => false, 'sort_order' => 2]);
    $foreign = flowtWallet(flowtUser(), ['sort_order' => 8]);
    $ids = match ($case) {
        'incomplete' => [$second->id],
        'duplicate' => [$second->id, $second->id],
        'archived' => [$second->id, $archived->id],
        'foreign' => [$second->id, $foreign->id],
        'empty' => [],
        'invalid' => [$second->id, 'invalid'],
    };
    $before = [$first->fresh()->getAttributes(), $second->fresh()->getAttributes(), $archived->fresh()->getAttributes(), $foreign->fresh()->getAttributes()];
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->putJson('/api/v1/flowt/wallets/order', ['wallet_ids' => $ids])->assertUnprocessable();
    expect([$first->fresh()->getAttributes(), $second->fresh()->getAttributes(), $archived->fresh()->getAttributes(), $foreign->fresh()->getAttributes()])->toEqual($before);
})->with(['incomplete', 'duplicate', 'archived', 'foreign', 'empty', 'invalid']);

it('allows an empty order only when there are no active wallets', function () {
    $user = flowtUser();
    flowtWallet($user, ['is_active' => false]);
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->putJson('/api/v1/flowt/wallets/order', ['wallet_ids' => []])->assertOk()->assertJsonPath('data', []);
});
