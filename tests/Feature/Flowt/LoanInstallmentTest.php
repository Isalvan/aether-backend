<?php

use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\Models\Wallet;
use Flowt\Wallets\Models\WalletDebtEntry;
use Flowt\Wallets\WalletDebts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = flowtUser();
    Auth::forgetGuards();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => $this->user->session_version]);
});

/** Prestamista «resto» y deudora con aportación fija, deuda abierta por subsanación y la cuota indicada. */
function loanWorld(object $test, int $debt, int $installment, array $borrower = []): array
{
    $lender = flowtWallet($test->user, ['name' => 'Ahorros', 'allocation_type' => 'remainder', 'wallet_type' => 'primary']);
    $wallet = flowtWallet($test->user, ['name' => 'Personal', 'allocation_type' => 'fixed', 'fixed_allocation_minor' => 10000,
        'top_up_target_minor' => $debt, 'top_up_source_wallet_id' => $lender->id, ...$borrower]);
    $test->postJson('/api/v1/flowt/wallets/'.$wallet->id.'/top-up')->assertCreated();
    $wallet->update(['debt_installment_minor' => $installment]);

    return [$lender, $wallet];
}

function incomeEntries(object $test, string $concept): array
{
    $id = $test->postJson('/api/v1/flowt/transactions', ['kind' => 'income', 'concept' => $concept, 'amount_minor' => 20000,
        'occurred_at' => '2026-06-01T12:00:00Z'])->assertCreated()->json('data.id');
    $transaction = Transaction::query()->findOrFail($id);

    return [$transaction->entries()->pluck('amount_minor', 'wallet_id')->all(),
        WalletDebtEntry::query()->where('transaction_id', $id)->pluck('amount_minor', 'borrower_wallet_id')->all()];
}

it('con nómina devuelve solo la cuota', function () {
    [$lender, $borrower] = loanWorld($this, 10400, 3467);
    [$entries, $repaid] = incomeEntries($this, 'Nómina junio');
    expect($entries)->toEqual([$borrower->id => 6533, $lender->id => 13467])
        ->and($repaid)->toEqual([$borrower->id => -3467])
        ->and(app(WalletDebts::class)->forUser($this->user->id)[$borrower->id]['outstanding_minor'])->toBe(6933);
});

it('un ingreso que no es nómina no devuelve nada si hay cuota', function () {
    [$lender, $borrower] = loanWorld($this, 10400, 3467);
    [$entries, $repaid] = incomeEntries($this, 'Bizum recibido');
    expect($entries)->toEqual([$borrower->id => 10000, $lender->id => 10000])->and($repaid)->toBe([]);
});

it('la última cuota devuelve solo la deuda restante', function () {
    [$lender, $borrower] = loanWorld($this, 599, 3467);
    [$entries, $repaid] = incomeEntries($this, 'Nómina junio');
    expect($entries)->toEqual([$borrower->id => 9401, $lender->id => 10599])
        ->and($repaid)->toEqual([$borrower->id => -599])
        ->and(app(WalletDebts::class)->forUser($this->user->id))->toBe([]);
});

it('la cuota es el tope de toda la nómina, aunque la cartera reciba por varias reglas', function () {
    [$lender, $borrower] = loanWorld($this, 10400, 3467, ['fixed_allocation_minor' => 1000,
        'extra_allocation_minor' => 5000, 'extra_allocation_months' => [6]]);
    [$entries, $repaid] = incomeEntries($this, 'Nómina junio');
    expect($entries)->toEqual([$borrower->id => 2533, $lender->id => 17467])
        ->and($repaid)->toEqual([$borrower->id => -3467]);
});

it('sin cuota se devuelve todo lo posible con cualquier ingreso, como antes', function () {
    [$lender, $borrower] = loanWorld($this, 10400, 3467);
    $borrower->update(['debt_installment_minor' => null]);
    [$entries, $repaid] = incomeEntries($this, 'Bizum recibido');
    expect($entries)->toEqual([$lender->id => 20000])->and($repaid)->toEqual([$borrower->id => -10000]);
});

it('saldar la deuda oculta la cuota, y subsanar sin deuda previa no hereda la de un préstamo anterior', function () {
    [, $borrower] = loanWorld($this, 10400, 3467);
    $this->postJson('/api/v1/flowt/wallets/'.$borrower->id.'/debt/settle')->assertCreated()
        ->assertJsonPath('data.wallet.debt', null)->assertJsonPath('data.wallet.debt_installment_minor', null);
    $this->postJson('/api/v1/flowt/wallets/'.$borrower->id.'/top-up')->assertCreated()
        ->assertJsonPath('data.wallet.debt_installment_minor', null);
    expect(Wallet::query()->findOrFail($borrower->id)->debt_installment_minor)->toBeNull();
});

it('recupera la cuota y su límite por nómina al anular una liquidación', function () {
    [$lender, $borrower] = loanWorld($this, 10400, 3467);
    $url = '/api/v1/flowt/wallets/'.$borrower->id;
    $settlement = $this->postJson($url.'/debt/settle')->assertCreated()
        ->assertJsonPath('data.wallet.debt_installment_minor', null)->json('data.transaction.id');

    $this->postJson('/api/v1/flowt/transactions/'.$settlement.'/void')->assertOk();
    $this->getJson($url)->assertOk()->assertJsonPath('data.debt.outstanding_minor', 10400)
        ->assertJsonPath('data.debt_installment_minor', 3467);

    [$entries, $repaid] = incomeEntries($this, 'Nómina junio');
    expect($entries)->toEqual([$borrower->id => 6533, $lender->id => 13467])
        ->and($repaid)->toEqual([$borrower->id => -3467]);
});

it('expone la cuota en la cartera', function () {
    [, $borrower] = loanWorld($this, 10400, 3467);
    $this->getJson('/api/v1/flowt/wallets/'.$borrower->id)->assertOk()->assertJsonPath('data.debt_installment_minor', 3467);
});
