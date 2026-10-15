<?php

use Flowt\Subscriptions\Models\Subscription;
use Flowt\Wallets\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

afterEach(function () {
    $this->travelBack();
});

it('lowers the subscriptions wallet when a scheduled cancellation becomes effective without any edit', function () {
    $this->travelTo('2026-03-10 12:00:00');
    $user = flowtUser();
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->postJson('/api/v1/flowt/subscriptions', [
        'name' => 'Servicio', 'total_amount_minor' => 1_000, 'frequency' => 'monthly', 'category' => 'otros',
    ])->assertCreated();
    $subscription = Subscription::query()->where('user_id', $user->id)->firstOrFail();
    $this->patchJson('/api/v1/flowt/subscriptions/'.$subscription->id, ['cancel_effective_date' => '2026-03-20'])->assertOk();
    $wallet = fn (): Wallet => Wallet::query()->where('user_id', $user->id)->where('wallet_type', 'subscriptions')->firstOrFail();
    expect($wallet()->fixed_allocation_minor)->toBe(1_000);

    $this->travelTo('2026-03-21 12:00:00');
    $this->artisan('flowt:subscriptions:sync')->assertSuccessful();

    expect($wallet()->fixed_allocation_minor)->toBe(0)->and($wallet()->goal_amount_minor)->toBeNull();
});
