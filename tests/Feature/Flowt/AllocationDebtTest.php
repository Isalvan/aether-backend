<?php

use Flowt\Transactions\Actions\RecordTransaction;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\Models\WalletDebtEntry;
use Flowt\Wallets\Models\WalletExtraApplication;
use Flowt\Wallets\WalletBalances;
use Flowt\Wallets\WalletDebts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = flowtUser();
    Auth::forgetGuards();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => $this->user->session_version]);
});

it('devuelve primero la deuda y deja el sobrante, sumando la devolución a la parte propia de la prestamista', function (int $amount, int $outstanding, int $borrowerShare, int $lenderShare) {
    $lender = flowtWallet($this->user, ['allocation_type' => 'remainder']);
    $borrower = flowtWallet($this->user, ['allocation_type' => 'fixed', 'fixed_allocation_minor' => 800,
        'top_up_target_minor' => 500, 'top_up_source_wallet_id' => $lender->id]);
    $this->postJson('/api/v1/flowt/wallets/'.$borrower->id.'/top-up')->assertCreated();
    $response = $this->postJson('/api/v1/flowt/transactions', ['kind' => 'income', 'concept' => 'Cobro', 'amount_minor' => $amount])->assertCreated();
    $transaction = Transaction::query()->findOrFail($response->json('data.id'));
    $expected = [$lender->id => $lenderShare];
    if ($borrowerShare > 0) {
        $expected[$borrower->id] = $borrowerShare;
    }
    expect($transaction->entries()->pluck('amount_minor', 'wallet_id')->all())->toEqual($expected)
        ->and(app(WalletBalances::class)->forWallet($this->user->id, $borrower->id))->toBe(500 + $borrowerShare)
        ->and(app(WalletBalances::class)->forWallet($this->user->id, $lender->id))->toBe(-500 + $lenderShare)
        ->and(WalletDebtEntry::query()->where('transaction_id', $transaction->id)->sole()->amount_minor)->toBe(-min($amount, 500));
    $this->getJson('/api/v1/flowt/wallets/'.$borrower->id)->assertOk()
        ->assertJsonPath('data.debt', $outstanding === 0 ? null : ['lender_wallet_id' => $lender->id, 'lender_wallet_name' => $lender->name, 'outstanding_minor' => $outstanding]);
})->with([[1000, 0, 300, 700], [200, 300, 0, 200]]);

it('devuelve la deuda en cada pasada, también en extras y resto, sin gastar dos veces el ingreso', function () {
    $lender = flowtWallet($this->user);
    $fixed = flowtWallet($this->user, ['allocation_type' => 'fixed', 'fixed_allocation_minor' => 40]);
    $extra = flowtWallet($this->user, ['extra_allocation_minor' => 30, 'extra_allocation_months' => [10]]);
    $percentage = flowtWallet($this->user, ['allocation_type' => 'percentage', 'allocation_basis_points' => 2500]);
    $remainder = flowtWallet($this->user, ['allocation_type' => 'remainder']);
    foreach ([$fixed, $extra, $percentage, $remainder] as $wallet) {
        $wallet->update(['top_up_target_minor' => 100, 'top_up_source_wallet_id' => $lender->id]);
        $this->postJson('/api/v1/flowt/wallets/'.$wallet->id.'/top-up')->assertCreated();
    }
    $response = $this->postJson('/api/v1/flowt/transactions', ['kind' => 'income', 'concept' => 'Nómina octubre', 'amount_minor' => 100,
        'occurred_at' => '2026-10-01T12:00:00Z'])->assertCreated()->assertJsonCount(1, 'data.entries');
    $transaction = Transaction::query()->findOrFail($response->json('data.id'));
    expect($transaction->entries()->pluck('amount_minor', 'wallet_id')->all())->toEqual([$lender->id => 100])
        ->and(WalletDebtEntry::query()->where('transaction_id', $transaction->id)->pluck('amount_minor', 'borrower_wallet_id')->all())
        ->toEqual([$fixed->id => -40, $extra->id => -30, $percentage->id => -25, $remainder->id => -5])
        ->and(WalletExtraApplication::query()->sole()->wallet_id)->toBe($extra->id);
});

it('no devuelve deuda a prestamistas archivadas o eliminadas', function (bool $deleted) {
    $lender = flowtWallet($this->user, ['allocation_type' => 'remainder']);
    $borrower = flowtWallet($this->user, ['allocation_type' => 'fixed', 'fixed_allocation_minor' => 100,
        'top_up_target_minor' => 500, 'top_up_source_wallet_id' => $lender->id]);
    $this->postJson('/api/v1/flowt/wallets/'.$borrower->id.'/top-up')->assertCreated();
    // Estado histórico introducido directamente: la API ya impide archivar con deuda.
    $deleted ? $lender->delete() : $lender->update(['is_active' => false]);
    $income = $this->postJson('/api/v1/flowt/transactions', ['kind' => 'income', 'concept' => 'Cobro', 'amount_minor' => 100])->assertCreated()->json('data.id');
    expect(Transaction::query()->findOrFail($income)->entries()->pluck('amount_minor', 'wallet_id')->all())->toEqual([$borrower->id => 100])
        ->and(WalletDebtEntry::query()->where('transaction_id', $income)->count())->toBe(0)
        ->and(app(WalletDebts::class)->forUser($this->user->id)[$borrower->id]['outstanding_minor'])->toBe(500);
})->with([false, true]);

it('respeta las carteras explícitas sin devoluciones ni extras', function (bool $entries) {
    $lender = flowtWallet($this->user);
    $borrower = flowtWallet($this->user, ['top_up_target_minor' => 500, 'top_up_source_wallet_id' => $lender->id,
        'extra_allocation_minor' => 100, 'extra_allocation_months' => [10]]);
    $this->postJson('/api/v1/flowt/wallets/'.$borrower->id.'/top-up')->assertCreated();
    $body = ['kind' => 'income', 'concept' => 'Nómina octubre', 'amount_minor' => 100, 'occurred_at' => '2026-10-01T12:00:00Z'];
    $body += $entries ? ['entries' => [['wallet_id' => $borrower->id, 'amount_minor' => 100]]] : ['wallet_id' => $borrower->id];
    $income = $this->postJson('/api/v1/flowt/transactions', $body)->assertCreated()->json('data.id');
    expect(Transaction::query()->findOrFail($income)->entries()->pluck('amount_minor', 'wallet_id')->all())->toEqual([$borrower->id => 100])
        ->and(WalletDebtEntry::query()->count())->toBe(1)->and(WalletExtraApplication::query()->count())->toBe(0)
        ->and(app(WalletDebts::class)->forUser($this->user->id)[$borrower->id]['outstanding_minor'])->toBe(500);
})->with([false, true]);

it('devuelve a una prestamista de metálico que no participa en el reparto ordinario', function () {
    $lender = flowtWallet($this->user, ['wallet_type' => 'cash']);
    $borrower = flowtWallet($this->user, ['allocation_type' => 'remainder', 'top_up_target_minor' => 500, 'top_up_source_wallet_id' => $lender->id]);
    $this->postJson('/api/v1/flowt/wallets/'.$borrower->id.'/top-up')->assertCreated();
    $income = $this->postJson('/api/v1/flowt/transactions', ['kind' => 'income', 'concept' => 'Ingreso', 'amount_minor' => 600])->assertCreated()->json('data.id');
    expect(Transaction::query()->findOrFail($income)->entries()->pluck('amount_minor', 'wallet_id')->all())->toEqual([$lender->id => 500, $borrower->id => 100]);
});

it('revierte ingreso, asientos y devolución si falla registrar la extra en la misma transacción', function () {
    $lender = flowtWallet($this->user, ['allocation_type' => 'remainder']);
    $borrower = flowtWallet($this->user, ['top_up_target_minor' => 500, 'top_up_source_wallet_id' => $lender->id,
        'extra_allocation_minor' => 100, 'extra_allocation_months' => [10]]);
    $this->postJson('/api/v1/flowt/wallets/'.$borrower->id.'/top-up')->assertCreated();
    $before = app(WalletBalances::class)->forUser($this->user->id);
    WalletExtraApplication::query();
    $dispatcher = WalletExtraApplication::getEventDispatcher();
    WalletExtraApplication::setEventDispatcher(clone $dispatcher);
    $repaymentInserted = false;
    WalletExtraApplication::creating(function (WalletExtraApplication $extra) use (&$repaymentInserted): void {
        $repaymentInserted = WalletDebtEntry::query()->where('transaction_id', $extra->transaction_id)->where('amount_minor', -100)->exists();
        throw new RuntimeException('Fallo al registrar la extra.');
    });
    try {
        expect(fn () => app(RecordTransaction::class)->execute($this->user->id, [
            'kind' => 'income', 'concept' => 'Nómina', 'amount_minor' => 100, 'occurred_at' => '2026-10-01T12:00:00Z',
        ], null))->toThrow(RuntimeException::class);
    } finally {
        WalletExtraApplication::setEventDispatcher($dispatcher);
    }
    expect($repaymentInserted)->toBeTrue()->and(Transaction::query()->count())->toBe(1)
        ->and(WalletDebtEntry::query()->count())->toBe(1)->and(WalletExtraApplication::query()->count())->toBe(0)
        ->and(app(WalletBalances::class)->forUser($this->user->id))->toEqual($before)
        ->and(app(WalletDebts::class)->forUser($this->user->id)[$borrower->id]['outstanding_minor'])->toBe(500);
});
