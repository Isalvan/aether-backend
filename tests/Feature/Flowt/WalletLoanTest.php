<?php

use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\Models\WalletDebtEntry;
use Flowt\Wallets\WalletBalances;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Platform\Audit\Models\AuditEntry;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = flowtUser();
    Auth::forgetGuards();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => $this->user->session_version]);
    $this->lender = flowtWallet($this->user, ['name' => 'Ahorros', 'allocation_type' => 'remainder', 'wallet_type' => 'primary']);
    $this->borrower = flowtWallet($this->user, ['name' => 'Personal', 'allocation_type' => 'fixed', 'fixed_allocation_minor' => 10000]);
    flowtPosted($this->user, 'income', 50000, [$this->lender->id => 50000]);
});

function lend(object $test, array $body = [])
{
    return $test->postJson('/api/v1/flowt/wallets/'.$test->borrower->id.'/loan',
        ['lender_wallet_id' => $test->lender->id, 'amount_minor' => 10400, 'months' => 3, ...$body]);
}

it('presta, abre la deuda y fija la cuota redondeada al alza', function () {
    $response = lend($this)->assertCreated()
        ->assertJsonPath('data.wallet.debt_installment_minor', 3467)
        ->assertJsonPath('data.wallet.debt.outstanding_minor', 10400)
        ->assertJsonPath('data.wallet.debt.lender_wallet_id', $this->lender->id)
        ->assertJsonPath('data.wallet.balance_minor', 10400)
        ->assertJsonPath('data.transaction.kind', 'transfer');
    $transaction = Transaction::query()->findOrFail($response->json('data.transaction.id'));
    expect($transaction->concept)->toBe('Préstamo a Personal')
        ->and($transaction->entries()->pluck('amount_minor', 'wallet_id')->all())->toEqual([$this->lender->id => -10400, $this->borrower->id => 10400])
        ->and(WalletDebtEntry::query()->sole()->amount_minor)->toBe(10400)
        ->and(app(WalletBalances::class)->forWallet($this->user->id, $this->lender->id))->toBe(39600)
        ->and(AuditEntry::query()->where('action', 'flowt.wallet.loan_received')->count())->toBe(1);
});

it('se devuelve en cuotas con cada nómina y no con otros ingresos', function () {
    lend($this)->assertCreated();
    $income = fn (string $concept) => Transaction::query()->findOrFail($this->postJson('/api/v1/flowt/transactions', [
        'kind' => 'income', 'concept' => $concept, 'amount_minor' => 20000, 'occurred_at' => '2026-06-01T12:00:00Z',
    ])->assertCreated()->json('data.id'))->entries()->pluck('amount_minor', 'wallet_id')->all();
    expect($income('Bizum recibido'))->toEqual([$this->borrower->id => 10000, $this->lender->id => 10000])
        ->and($income('Nómina junio'))->toEqual([$this->borrower->id => 6533, $this->lender->id => 13467])
        ->and($income('Nómina julio'))->toEqual([$this->borrower->id => 6533, $this->lender->id => 13467])
        ->and($income('Nómina agosto'))->toEqual([$this->borrower->id => 6534, $this->lender->id => 13466]);
    $this->getJson('/api/v1/flowt/wallets/'.$this->borrower->id)->assertOk()->assertJsonPath('data.debt', null);
});

it('rechaza préstamos no válidos', function (Closure $setup, array $body, string $field) {
    $setup($this);
    lend($this, $body)->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(WalletDebtEntry::query()->count())->toBe($field === 'wallet' ? 1 : 0);
})->with([
    'saldo insuficiente' => [fn () => null, ['amount_minor' => 50001], 'amount_minor'],
    'plazo fuera de rango' => [fn () => null, ['months' => 37], 'months'],
    'plazo cero' => [fn () => null, ['months' => 0], 'months'],
    'importe no entero' => [fn () => null, ['amount_minor' => '100'], 'amount_minor'],
    'misma cartera' => [fn ($test) => $test->lender = $test->borrower, [], 'lender_wallet_id'],
    'prestamista de metálico' => [fn ($test) => $test->lender->update(['wallet_type' => 'cash']), [], 'lender_wallet_id'],
    'prestamista archivada' => [fn ($test) => $test->lender->update(['is_active' => false]), [], 'lender_wallet_id'],
    'prestamista ajena' => [fn ($test) => $test->lender = flowtWallet(flowtUser()), [], 'lender_wallet_id'],
    'préstamo pendiente' => [fn ($test) => lend($test)->assertCreated(), [], 'wallet'],
]);

it('no deja prestar a una cartera ajena', function () {
    $other = flowtWallet(flowtUser());
    $this->postJson('/api/v1/flowt/wallets/'.$other->id.'/loan', ['lender_wallet_id' => $this->lender->id, 'amount_minor' => 100, 'months' => 1])
        ->assertNotFound();
    expect(WalletDebtEntry::query()->count())->toBe(0);
});
