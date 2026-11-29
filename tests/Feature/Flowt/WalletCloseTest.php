<?php

use Flowt\Wallets\Models\Wallet;
use Flowt\Wallets\WalletBalances;
use Flowt\Wallets\WalletDebts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = flowtUser();
    Auth::forgetGuards();
    $this->actingAs($this->owner, 'web')->withSession(['session_version' => $this->owner->session_version]);
    $this->balance = fn (Wallet $wallet): int => app(WalletBalances::class)->forWallet($this->owner->id, $wallet->id);
});

it('reparte el saldo automáticamente: fijas, porcentajes y resto, y archiva la cartera', function () {
    $main = flowtWallet($this->owner, ['name' => 'Principal', 'wallet_type' => 'primary', 'allocation_type' => 'remainder', 'sort_order' => 0]);
    $fixed = flowtWallet($this->owner, ['name' => 'Fija', 'allocation_type' => 'fixed', 'fixed_allocation_minor' => 300, 'sort_order' => 1]);
    $percent = flowtWallet($this->owner, ['name' => 'Porcentaje', 'allocation_type' => 'percentage', 'allocation_basis_points' => 5000, 'sort_order' => 2]);
    $closing = flowtWallet($this->owner, ['name' => 'Viajes', 'sort_order' => 3]);
    flowtPosted($this->owner, 'income', 1000, [$closing->id => 1000]);

    $this->postJson('/api/v1/flowt/wallets/'.$closing->id.'/close', ['mode' => 'auto'])->assertOk()
        ->assertJsonPath('data.archived', true)->assertJsonPath('data.wallet.is_active', false)
        ->assertJsonPath('data.transaction.kind', 'transfer')->assertJsonPath('data.transaction.amount_minor', 1000);
    expect(($this->balance)($fixed))->toBe(300)->and(($this->balance)($percent))->toBe(500)
        ->and(($this->balance)($main))->toBe(200)->and(($this->balance)($closing))->toBe(0);
});

it('reparte a mano el saldo exacto y rechaza un reparto que no cuadra', function () {
    $a = flowtWallet($this->owner, ['name' => 'A']);
    $b = flowtWallet($this->owner, ['name' => 'B']);
    $closing = flowtWallet($this->owner, ['name' => 'Cerrar']);
    flowtPosted($this->owner, 'income', 900, [$closing->id => 900]);
    $url = '/api/v1/flowt/wallets/'.$closing->id.'/close';
    $this->postJson($url, ['mode' => 'manual', 'allocations' => [['wallet_id' => $a->id, 'amount_minor' => 100]]])
        ->assertUnprocessable()->assertJsonValidationErrors('allocations');
    expect($closing->fresh()->is_active)->toBeTrue();
    $this->postJson($url, ['mode' => 'manual', 'allocations' => [['wallet_id' => $a->id, 'amount_minor' => 400], ['wallet_id' => $b->id, 'amount_minor' => 500]]])->assertOk();
    expect(($this->balance)($a))->toBe(400)->and(($this->balance)($b))->toBe(500);
});

it('elimina sin más una cartera sin movimientos', function () {
    flowtWallet($this->owner, ['name' => 'Otra']);
    $empty = flowtWallet($this->owner, ['name' => 'Vacía']);
    $this->postJson('/api/v1/flowt/wallets/'.$empty->id.'/close', ['mode' => 'auto'])->assertOk()->assertJsonPath('data.archived', false);
    expect(Wallet::query()->whereKey($empty->id)->exists())->toBeFalse();
});

it('pasa la deuda a otra cartera con su cuota, o la cancela si va a la prestamista', function () {
    $lender = flowtWallet($this->owner, ['name' => 'Ahorro']);
    $borrower = flowtWallet($this->owner, ['name' => 'Coche']);
    $heir = flowtWallet($this->owner, ['name' => 'Heredera']);
    flowtPosted($this->owner, 'income', 5000, [$lender->id => 5000]);
    $this->postJson('/api/v1/flowt/wallets/'.$borrower->id.'/loan', ['lender_wallet_id' => $lender->id, 'amount_minor' => 1200, 'months' => 4])->assertCreated();
    $url = '/api/v1/flowt/wallets/'.$borrower->id.'/close';
    $this->postJson($url, ['mode' => 'auto'])->assertUnprocessable()->assertJsonValidationErrors('mode');
    $this->postJson('/api/v1/flowt/wallets/'.$lender->id.'/close', ['mode' => 'auto'])->assertConflict();

    $this->postJson($url, ['mode' => 'debt', 'debt_assignee_wallet_id' => $heir->id])->assertOk()->assertJsonPath('data.archived', true);
    $debts = app(WalletDebts::class)->forUser($this->owner->id);
    expect($debts)->toHaveKey($heir->id)->not->toHaveKey($borrower->id)
        ->and($debts[$heir->id]['outstanding_minor'])->toBe(1200)->and($debts[$heir->id]['lender_wallet_id'])->toBe($lender->id)
        ->and($heir->fresh()->debt_installment_minor)->toBe(300)->and(($this->balance)($heir))->toBe(1200);

    $this->postJson('/api/v1/flowt/wallets/'.$heir->id.'/close', ['mode' => 'debt', 'debt_assignee_wallet_id' => $lender->id])->assertOk();
    expect(app(WalletDebts::class)->forUser($this->owner->id))->toBe([])->and(($this->balance)($lender))->toBe(5000);
});

it('al marcar una principal o una de resto, la anterior deja de serlo en la misma operación', function () {
    $old = flowtWallet($this->owner, ['name' => 'Vieja', 'wallet_type' => 'primary', 'allocation_type' => 'remainder']);
    $new = flowtWallet($this->owner, ['name' => 'Nueva']);
    $this->patchJson('/api/v1/flowt/wallets/'.$new->id, ['wallet_type' => 'primary', 'allocation_type' => 'remainder'])->assertOk()
        ->assertJsonPath('data.wallet_type', 'primary')->assertJsonPath('data.allocation_type', 'remainder');
    $old->refresh();
    expect($old->wallet_type)->toBe('standard')->and($old->allocation_type)->toBe('fixed')->and($old->fixed_allocation_minor)->toBe(0);
    $this->postJson('/api/v1/flowt/wallets', ['name' => 'Tercera', 'wallet_type' => 'primary'])->assertCreated();
    expect($new->fresh()->wallet_type)->toBe('standard')->and($new->fresh()->allocation_type)->toBe('remainder');
});

it('limita el traspaso al tope de la destino y manda el excedente a la de resto', function () {
    $rest = flowtWallet($this->owner, ['name' => 'Resto', 'allocation_type' => 'remainder', 'sort_order' => 0]);
    $from = flowtWallet($this->owner, ['name' => 'Origen', 'sort_order' => 1]);
    $capped = flowtWallet($this->owner, ['name' => 'Tope', 'goal_amount_minor' => 1000, 'cap_at_goal' => true, 'sort_order' => 2]);
    flowtPosted($this->owner, 'income', 3000, [$from->id => 2000, $capped->id => 800, $rest->id => 200]);

    $this->postJson('/api/v1/flowt/transactions', ['kind' => 'transfer', 'concept' => 'Ahorro', 'amount_minor' => 700, 'from_wallet_id' => $from->id, 'to_wallet_id' => $capped->id])
        ->assertCreated()->assertJsonPath('data.amount_minor', 700);
    expect(($this->balance)($capped))->toBe(1000)->and(($this->balance)($rest))->toBe(700)->and(($this->balance)($from))->toBe(1300);

    $this->postJson('/api/v1/flowt/transactions', ['kind' => 'transfer', 'concept' => 'Rebote', 'amount_minor' => 100, 'from_wallet_id' => $rest->id, 'to_wallet_id' => $capped->id])
        ->assertUnprocessable()->assertJsonValidationErrors('to_wallet_id');
});
