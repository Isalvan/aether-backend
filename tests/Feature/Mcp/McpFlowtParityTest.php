<?php

use Carbon\CarbonImmutable;
use Flowt\Subscriptions\Models\Subscription;
use Flowt\Transactions\Models\TransactionDismissal;
use Flowt\Wallets\Models\Wallet;
use Flowt\Wallets\WalletBalances;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20T10:00:00Z'));
    $this->user = flowtUser();
    $this->main = flowtWallet($this->user, ['name' => 'Principal', 'wallet_type' => 'primary']);
    flowtPosted($this->user, 'income', 10000, [$this->main->id => 10000]);
    $this->write = mcpToken($this->user, write: true);
});

it('retira efectivo a la cartera de Efectivo, que se crea si no existe', function () {
    $result = mcpJson(mcpTool($this->write, 'withdraw_cash', ['wallet' => $this->main->id, 'amount_minor' => 4000, 'concept' => 'Cajero Sol']))['data'];
    expect($result['wallet']['wallet_type'])->toBe('cash')->and($result['transaction']['kind'])->toBe('transfer')
        ->and($result['transaction']['concept'])->toBe('Retirada de efectivo: Cajero Sol');
    $balances = app(WalletBalances::class)->forUser($this->user->id);
    expect($balances[$this->main->id])->toBe(6000)->and($balances[$result['wallet']['id']])->toBe(4000);

    // La segunda reutiliza la misma cartera de Efectivo; sin saldo suficiente, error.
    mcpJson(mcpTool($this->write, 'withdraw_cash', ['wallet' => $this->main->id, 'amount_minor' => 1000, 'concept' => 'Otro']));
    expect(Wallet::query()->where('user_id', $this->user->id)->where('wallet_type', 'cash')->count())->toBe(1)
        ->and(mcpTool($this->write, 'withdraw_cash', ['wallet' => $this->main->id, 'amount_minor' => 999999, 'concept' => 'x'])->json('result.isError'))->toBeTrue()
        ->and(mcpTool($this->write, 'withdraw_cash', ['wallet' => $result['wallet']['id'], 'amount_minor' => 10, 'concept' => 'x'])->json('result.isError'))->toBeTrue();
});

it('programa y retira la baja de una suscripción y la elimina', function () {
    $subscription = mcpJson(mcpTool($this->write, 'create_subscription', [
        'name' => 'Música', 'total_amount_minor' => 999, 'frequency' => 'monthly', 'category' => 'musica', 'start_date' => '2026-01-05', 'payment_day' => 5,
    ]))['data'];
    $cancelled = mcpJson(mcpTool($this->write, 'cancel_subscription', ['subscription' => $subscription['id']]))['data'];
    expect($cancelled['cancel_effective_date'])->toBe('2026-12-05')->and($cancelled['effectively_active'])->toBeTrue()
        ->and($cancelled['next_charge_date'])->toBeNull();
    expect(mcpJson(mcpTool($this->write, 'cancel_subscription', ['subscription' => $subscription['id'], 'undo' => true]))['data']['cancel_effective_date'])->toBeNull();

    mcpTool($this->write, 'delete_subscription', ['subscription' => $subscription['id']])->assertOk();
    expect(Subscription::query()->whereKey($subscription['id'])->exists())->toBeFalse();
});

it('cierra y recupera una cartera y descarta avisos por MCP', function () {
    $travel = flowtWallet($this->user, ['name' => 'Viajes']);
    flowtPosted($this->user, 'transfer', 3000, [$this->main->id => -3000, $travel->id => 3000]);
    $closed = mcpJson(mcpTool($this->write, 'close_wallet', ['wallet' => $travel->id, 'mode' => 'auto']))['data'];
    expect($closed['archived'])->toBeTrue()
        ->and(app(WalletBalances::class)->forUser($this->user->id)[$this->main->id])->toBe(10000);
    expect(mcpJson(mcpTool($this->write, 'restore_wallet', ['wallet' => $travel->id]))['data']['is_active'])->toBeTrue();

    $a = flowtPosted($this->user, 'expense', 500, [$this->main->id => -500]);
    $b = flowtPosted($this->user, 'expense', 500, [$this->main->id => -500]);
    mcpTool($this->write, 'dismiss_duplicate', ['transaction' => $a->id, 'other' => $b->id])->assertOk();
    expect(TransactionDismissal::query()->where('kind', TransactionDismissal::KIND_DUPLICATE)->count())->toBe(2);
});
