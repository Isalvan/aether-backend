<?php

use Carbon\CarbonImmutable;
use Flowt\Subscriptions\Models\Subscription;
use Flowt\Wallets\Models\Wallet;
use Flowt\Wallets\WalletBalances;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = flowtUser();
    Auth::forgetGuards();
    $this->actingAs($this->owner, 'web')->withSession(['session_version' => $this->owner->session_version]);
    $this->travelTo(CarbonImmutable::parse('2026-10-13T12:00:00Z'));
    $this->body = ['name' => 'Servicio', 'total_amount_minor' => 1200, 'frequency' => 'monthly', 'category' => 'software'];
});

afterEach(function () {
    $this->travelBack();
});

it('crea una única cartera al final del orden y mantiene aportación y objetivo al mutar', function () {
    flowtWallet($this->owner, ['sort_order' => 3]);
    $id = $this->postJson('/api/v1/flowt/subscriptions', $this->body)->assertCreated()->json('data.id');
    $wallet = Wallet::query()->where('user_id', $this->owner->id)->where('wallet_type', 'subscriptions')->firstOrFail();
    expect($wallet->name)->toBe('Suscripciones')->and($wallet->sort_order)->toBe(4)
        ->and($wallet->cap_at_goal)->toBeFalse()->and($wallet->fixed_allocation_minor)->toBe(1200)->and($wallet->goal_amount_minor)->toBe(1200);
    flowtPosted($this->owner, 'income', 5432, [$wallet->id => 5432]);
    $second = $this->postJson('/api/v1/flowt/subscriptions', [...$this->body, 'frequency' => 'annual', 'total_amount_minor' => 10000])->assertCreated()->json('data.id');
    expect($wallet->fresh()->fixed_allocation_minor)->toBe(2033)->and($wallet->fresh()->goal_amount_minor)->toBe(2033);
    $this->patchJson('/api/v1/flowt/subscriptions/'.$id, ['total_amount_minor' => 2400])->assertOk();
    expect($wallet->fresh()->fixed_allocation_minor)->toBe(3233)->and($wallet->fresh()->goal_amount_minor)->toBe(3233);
    $this->patchJson('/api/v1/flowt/subscriptions/'.$id, ['frequency' => 'quarterly'])->assertOk();
    expect($wallet->fresh()->fixed_allocation_minor)->toBe(1633)->and($wallet->fresh()->goal_amount_minor)->toBe(1633);
    $this->patchJson('/api/v1/flowt/subscriptions/'.$id, ['is_active' => false])->assertOk();
    expect($wallet->fresh()->fixed_allocation_minor)->toBe(833)->and($wallet->fresh()->goal_amount_minor)->toBe(833);
    $this->patchJson('/api/v1/flowt/subscriptions/'.$second, ['cancel_effective_date' => '2026-10-13'])->assertOk();
    expect($wallet->fresh()->fixed_allocation_minor)->toBe(0)->and($wallet->fresh()->goal_amount_minor)->toBeNull();
    $this->patchJson('/api/v1/flowt/subscriptions/'.$second, ['cancel_effective_date' => null])->assertOk();
    expect($wallet->fresh()->fixed_allocation_minor)->toBe(833);
    $this->deleteJson('/api/v1/flowt/subscriptions/'.$second)->assertNoContent();
    expect($wallet->fresh()->fixed_allocation_minor)->toBe(0)->and($wallet->fresh()->goal_amount_minor)->toBeNull()
        ->and($wallet->fresh()->cap_at_goal)->toBeFalse()
        ->and(app(WalletBalances::class)->forWallet($this->owner->id, $wallet->id))->toBe(5432)
        ->and(Wallet::query()->where('wallet_type', 'subscriptions')->count())->toBe(1);
});

it('cuenta la cuota del usuario y redondea una vez el conjunto de la cartera', function () {
    $first = $this->postJson('/api/v1/flowt/subscriptions', [...$this->body, 'frequency' => 'annual', 'total_amount_minor' => 10000, 'user_amount_minor' => 6])->assertCreated()->json('data.wallet_id');
    $this->postJson('/api/v1/flowt/subscriptions', [...$this->body, 'frequency' => 'annual', 'total_amount_minor' => 6])->assertCreated()->assertJsonPath('data.wallet_id', $first);
    $wallet = Wallet::query()->findOrFail($first);
    expect($wallet->fixed_allocation_minor)->toBe(1)->and($wallet->goal_amount_minor)->toBe(1);
});

it('no cuenta las asociadas a otra cartera ni cambia saldo o cap_at_goal existentes', function () {
    $wallet = flowtWallet($this->owner, ['wallet_type' => 'subscriptions', 'cap_at_goal' => true]);
    $other = flowtWallet($this->owner, ['name' => 'Otra']);
    flowtPosted($this->owner, 'income', 500, [$wallet->id => 500]);
    $id = $this->postJson('/api/v1/flowt/subscriptions', [...$this->body, 'wallet_id' => $wallet->id])->assertCreated()->json('data.id');
    $this->postJson('/api/v1/flowt/subscriptions', [...$this->body, 'total_amount_minor' => 9900, 'wallet_id' => $other->id])->assertCreated();
    expect($wallet->fresh()->fixed_allocation_minor)->toBe(1200)->and($wallet->fresh()->cap_at_goal)->toBeTrue();
    $this->patchJson('/api/v1/flowt/subscriptions/'.$id, ['wallet_id' => $other->id])->assertOk();
    expect($wallet->fresh()->fixed_allocation_minor)->toBe(0)->and($wallet->fresh()->goal_amount_minor)->toBeNull()
        ->and($wallet->fresh()->cap_at_goal)->toBeTrue()->and(app(WalletBalances::class)->forWallet($this->owner->id, $wallet->id))->toBe(500);
    $this->getJson('/api/v1/flowt/subscriptions')->assertOk()->assertJsonPath('meta.monthly_total_minor', 11100);
});

it('no crea cartera con solo inactivas o asignadas a otra cartera', function () {
    $this->postJson('/api/v1/flowt/subscriptions', [...$this->body, 'is_active' => false])->assertCreated()->assertJsonPath('data.wallet_id', null);
    $wallet = flowtWallet($this->owner);
    $this->postJson('/api/v1/flowt/subscriptions', [...$this->body, 'wallet_id' => $wallet->id])->assertCreated();
    expect(Wallet::query()->where('wallet_type', 'subscriptions')->count())->toBe(0);
});

it('deshace alta y auditoría si no puede crear una cartera por el límite', function () {
    config(['flowt.max_wallets' => 1]);
    flowtWallet($this->owner);
    $this->postJson('/api/v1/flowt/subscriptions', $this->body)->assertUnprocessable()->assertJsonValidationErrors('wallet_id');
    expect(Subscription::query()->count())->toBe(0);
    $this->assertDatabaseMissing('audit_entries', ['action' => 'flowt.subscription.created']);
});
