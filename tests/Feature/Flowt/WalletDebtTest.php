<?php

use Flowt\Transactions\Actions\VoidTransaction;
use Flowt\Transactions\Exceptions\NegativeWalletDebt;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\Actions\SettleWalletDebt;
use Flowt\Wallets\Models\WalletDebtEntry;
use Flowt\Wallets\WalletBalances;
use Flowt\Wallets\WalletDebts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Audit\Models\AuditEntry;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = flowtUser();
    $this->lender = flowtWallet($this->user, ['name' => 'Prestamista', 'allocation_type' => 'remainder']);
    $this->borrower = flowtWallet($this->user, ['name' => 'Deudora', 'top_up_target_minor' => 500,
        'top_up_source_wallet_id' => $this->lender->id, 'allocation_type' => 'fixed', 'fixed_allocation_minor' => 300]);
    Auth::forgetGuards();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => $this->user->session_version]);
});

it('salda todo lo pendiente mediante una transferencia y audita sin importes', function () {
    $url = '/api/v1/flowt/wallets/'.$this->borrower->id;
    $this->postJson($url.'/top-up')->assertCreated();
    $response = $this->postJson($url.'/debt/settle')->assertCreated()->assertJsonPath('data.wallet.debt', null)
        ->assertJsonPath('data.wallet.balance_minor', 0)->assertJsonPath('data.transaction.kind', 'transfer')
        ->assertJsonPath('data.transaction.source', 'automation')->assertJsonPath('data.transaction.concept', 'Devolución a Prestamista');
    $transaction = Transaction::query()->findOrFail($response->json('data.transaction.id'));
    expect($transaction->entries()->pluck('amount_minor', 'wallet_id')->all())->toEqual([$this->borrower->id => -500, $this->lender->id => 500])
        ->and(app(WalletBalances::class)->forWallet($this->user->id, $this->lender->id))->toBe(0)
        ->and(app(WalletDebts::class)->forUser($this->user->id))->toBe([]);
    $audit = AuditEntry::query()->where('action', 'flowt.wallet.debt_settled')->sole();
    expect($audit->target_id)->toBe($this->borrower->id)->and($audit->metadata)->toBe([]);
    $this->postJson($url.'/debt/settle')->assertUnprocessable()->assertJsonValidationErrors('wallet');
});

it('anular un préstamo sin devoluciones elimina la deuda conservando el apunte', function () {
    $loan = $this->postJson('/api/v1/flowt/wallets/'.$this->borrower->id.'/top-up')->assertCreated()->json('data.transaction.id');
    $this->postJson('/api/v1/flowt/transactions/'.$loan.'/void')->assertOk();
    expect(app(WalletDebts::class)->forUser($this->user->id))->toBe([])
        ->and(WalletDebtEntry::query()->count())->toBe(1)
        ->and(app(WalletBalances::class)->forWallet($this->user->id, $this->borrower->id))->toBe(0);
});

it('anular una devolución restaura la deuda y bloquea anular el préstamo parcialmente devuelto', function () {
    $loan = $this->postJson('/api/v1/flowt/wallets/'.$this->borrower->id.'/top-up')->assertCreated()->json('data.transaction.id');
    $repayment = $this->postJson('/api/v1/flowt/transactions', ['kind' => 'income', 'concept' => 'Ingreso', 'amount_minor' => 100])
        ->assertCreated()->json('data.id');
    $transaction = Transaction::query()->findOrFail($loan);
    $before = $transaction->fresh()->getAttributes();
    $balances = app(WalletBalances::class)->forUser($this->user->id);
    $entries = WalletDebtEntry::query()->get()->toArray();
    $auditCount = AuditEntry::query()->count();
    $this->postJson('/api/v1/flowt/transactions/'.$loan.'/void')->assertConflict()->assertExactJson([
        'message' => 'No se puede anular: dejaría una deuda entre carteras en negativo. Anula antes las devoluciones posteriores.',
    ]);
    expect(fn () => app(VoidTransaction::class)->execute($this->user, $loan))->toThrow(NegativeWalletDebt::class);
    expect($transaction->fresh()->getAttributes())->toEqual($before)
        ->and(app(WalletBalances::class)->forUser($this->user->id))->toEqual($balances)
        ->and(WalletDebtEntry::query()->get()->toArray())->toEqual($entries)->and(AuditEntry::query()->count())->toBe($auditCount)
        ->and(app(WalletDebts::class)->forUser($this->user->id)[$this->borrower->id]['outstanding_minor'])->toBe(400);
    $this->postJson('/api/v1/flowt/transactions/'.$repayment.'/void')->assertOk();
    expect(app(WalletDebts::class)->forUser($this->user->id)[$this->borrower->id]['outstanding_minor'])->toBe(500);
    $this->postJson('/api/v1/flowt/transactions/'.$loan.'/void')->assertOk();
    expect(app(WalletDebts::class)->forUser($this->user->id))->toBe([]);
});

it('no permite archivar ni eliminar ninguno de los dos lados de una deuda', function (string $side) {
    $this->postJson('/api/v1/flowt/wallets/'.$this->borrower->id.'/top-up')->assertCreated();
    $wallet = $side === 'borrower' ? $this->borrower : $this->lender;
    $before = $wallet->fresh()->getAttributes();
    $this->patchJson('/api/v1/flowt/wallets/'.$wallet->id, ['is_active' => false])->assertUnprocessable()->assertJsonValidationErrors('is_active');
    $this->deleteJson('/api/v1/flowt/wallets/'.$wallet->id)->assertConflict()->assertJsonPath('message', 'Hay que saldar la deuda entre carteras antes de eliminarla.');
    expect($wallet->fresh()->getAttributes())->toEqual($before);
})->with(['borrower', 'lender']);

it('consulta todas las deudas del listado en una única agregación', function () {
    $this->postJson('/api/v1/flowt/wallets/'.$this->borrower->id.'/top-up')->assertCreated();
    flowtWallet($this->user);
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        if (str_contains($query->sql, 'flowt_wallet_debt_entries')) {
            $queries[] = $query->sql;
        }
    });
    $response = $this->getJson('/api/v1/flowt/wallets')->assertOk()->assertJsonCount(3, 'data');
    expect($queries)->toHaveCount(1)
        ->and(collect($response->json('data'))->firstWhere('id', $this->borrower->id)['debt']['outstanding_minor'])->toBe(500);
});

it('aísla las acciones y las deudas de otras cuentas sin revelar identificadores', function () {
    $other = flowtUser();
    $lender = flowtWallet($other);
    $borrower = flowtWallet($other);
    $loan = flowtPosted($other, 'transfer', 100, [$lender->id => -100, $borrower->id => 100]);
    WalletDebtEntry::query()->create(['user_id' => $other->id, 'borrower_wallet_id' => $borrower->id, 'lender_wallet_id' => $lender->id,
        'transaction_id' => $loan->id, 'amount_minor' => 100]);
    $before = $borrower->fresh()->getAttributes();
    foreach (['top-up', 'debt/settle'] as $suffix) {
        $missing = $this->postJson('/api/v1/flowt/wallets/'.Str::uuid7().'/'.$suffix)->assertNotFound()->json();
        $this->postJson('/api/v1/flowt/wallets/'.$borrower->id.'/'.$suffix)->assertNotFound()->assertExactJson($missing);
    }
    $this->getJson('/api/v1/flowt/wallets')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.debt', null)->assertJsonPath('data.1.debt', null);
    expect(app(WalletDebts::class)->forUser($this->user->id))->toBe([])->and($borrower->fresh()->getAttributes())->toEqual($before);
    $this->postJson('/api/v1/flowt/wallets/'.$this->borrower->id.'/top-up')->assertCreated()->assertJsonPath('data.wallet.debt.outstanding_minor', 500);
    expect(app(WalletDebts::class)->forUser($other->id)[$borrower->id]['outstanding_minor'])->toBe(100);
});

it('rechaza una suma de deuda fuera del rango exacto sin truncarla', function () {
    foreach ([999_999_999_999_999_999, 1] as $amount) {
        $loan = flowtPosted($this->user, 'transfer', $amount, [$this->lender->id => -$amount, $this->borrower->id => $amount]);
        WalletDebtEntry::query()->create(['user_id' => $this->user->id, 'borrower_wallet_id' => $this->borrower->id,
            'lender_wallet_id' => $this->lender->id, 'transaction_id' => $loan->id, 'amount_minor' => $amount]);
    }
    expect(fn () => app(WalletDebts::class)->forUser($this->user->id))->toThrow(OverflowException::class);
});

it('no restaura una segunda prestamista al anular una devolución antigua', function () {
    $url = '/api/v1/flowt/wallets/'.$this->borrower->id;
    $this->postJson($url.'/top-up')->assertCreated();
    $oldReturn = $this->postJson($url.'/debt/settle')->assertCreated()->json('data.transaction.id');
    $otherLender = flowtWallet($this->user);
    $this->patchJson($url, ['top_up_source_wallet_id' => $otherLender->id])->assertOk();
    $this->postJson($url.'/top-up')->assertCreated();
    $before = Transaction::query()->findOrFail($oldReturn)->fresh()->getAttributes();
    $this->postJson('/api/v1/flowt/transactions/'.$oldReturn.'/void')->assertConflict();
    expect(Transaction::query()->findOrFail($oldReturn)->fresh()->getAttributes())->toEqual($before)
        ->and(app(WalletDebts::class)->forUser($this->user->id)[$this->borrower->id]['lender_wallet_id'])->toBe($otherLender->id);
});

it('suma deudas grandes exactamente sin pasar por coma flotante', function () {
    foreach ([9_007_199_254_740_993, 1] as $amount) {
        $loan = flowtPosted($this->user, 'transfer', $amount, [$this->lender->id => -$amount, $this->borrower->id => $amount]);
        WalletDebtEntry::query()->create(['user_id' => $this->user->id, 'borrower_wallet_id' => $this->borrower->id,
            'lender_wallet_id' => $this->lender->id, 'transaction_id' => $loan->id, 'amount_minor' => $amount]);
    }
    expect(app(WalletDebts::class)->forUser($this->user->id)[$this->borrower->id]['outstanding_minor'])->toBe(9_007_199_254_740_994)
        ->and(app(WalletDebts::class)->forPair($this->user->id, $this->borrower->id, $this->lender->id))->toBe(9_007_199_254_740_994);
});

it('revierte la devolución y su apunte si falla la auditoría', function () {
    $this->postJson('/api/v1/flowt/wallets/'.$this->borrower->id.'/top-up')->assertCreated();
    $balances = app(WalletBalances::class)->forUser($this->user->id);
    AuditEntry::query();
    $dispatcher = AuditEntry::getEventDispatcher();
    AuditEntry::setEventDispatcher(clone $dispatcher);
    AuditEntry::creating(function (AuditEntry $entry): void {
        if ($entry->action === 'flowt.wallet.debt_settled') {
            throw new RuntimeException('Fallo de auditoría de prueba.');
        }
    });
    try {
        expect(fn () => app(SettleWalletDebt::class)->execute($this->user, $this->borrower->id))->toThrow(RuntimeException::class);
    } finally {
        AuditEntry::setEventDispatcher($dispatcher);
    }
    expect(Transaction::query()->count())->toBe(1)->and(WalletDebtEntry::query()->count())->toBe(1)
        ->and(app(WalletBalances::class)->forUser($this->user->id))->toEqual($balances)
        ->and(app(WalletDebts::class)->forUser($this->user->id)[$this->borrower->id]['outstanding_minor'])->toBe(500);
});
