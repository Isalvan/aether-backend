<?php

use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\Models\TransactionCompensation;
use Flowt\Transactions\Models\TransactionEntry;
use Flowt\Wallets\Models\Wallet;
use Flowt\Wallets\Models\WalletDebtEntry;
use Flowt\Wallets\WalletBalances;
use Flowt\Wallets\WalletDebts;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('refuses to change the accounting data of a posted transaction through the model', function (array $changes) {
    $user = flowtUser();
    $wallet = flowtWallet($user);
    $transaction = flowtPosted($user, 'income', 100, [$wallet->id => 100]);

    expect(fn () => $transaction->forceFill($changes)->save())->toThrow(LogicException::class)
        ->and($transaction->fresh()->amount_minor)->toBe(100)
        ->and($transaction->fresh()->kind)->toBe('income');
})->with([
    'importe' => [['amount_minor' => 200]],
    'tipo' => [['kind' => 'expense']],
    'divisa' => [['currency' => 'USD']],
    'origen' => [['source' => 'migration']],
    'estado inventado' => [['status' => 'pending']],
]);

it('refuses to move a posted transaction to another account through the model', function () {
    $user = flowtUser();
    $other = flowtUser();
    $transaction = flowtPosted($user, 'income', 100, [flowtWallet($user)->id => 100]);

    expect(fn () => $transaction->forceFill(['user_id' => $other->id])->save())->toThrow(LogicException::class);
});

it('allows descriptive edits and voiding, and freezes a voided transaction', function () {
    $user = flowtUser();
    $transaction = flowtPosted($user, 'income', 100, [flowtWallet($user)->id => 100]);

    $transaction->update(['concept' => 'Corregido', 'notes' => 'Nota']);
    $transaction->forceFill(['status' => Transaction::STATUS_VOIDED, 'voided_at' => now()])->save();

    expect($transaction->fresh()->concept)->toBe('Corregido')
        ->and($transaction->fresh()->isVoided())->toBeTrue()
        ->and(fn () => $transaction->fresh()->update(['concept' => 'Otra vez']))->toThrow(LogicException::class);
});

it('rejects in the database an entry that crosses accounts', function () {
    $user = flowtUser();
    $other = flowtUser();
    $transaction = flowtPosted($user, 'income', 100, [flowtWallet($user)->id => 100]);
    $foreignWallet = flowtWallet($other);

    $insert = fn (string $entryUser, string $walletId) => DB::transaction(fn () => TransactionEntry::query()->create([
        'transaction_id' => $transaction->id, 'user_id' => $entryUser, 'wallet_id' => $walletId, 'amount_minor' => 50,
    ]));

    expect(fn () => $insert($user->id, $foreignWallet->id))->toThrow(QueryException::class)
        ->and(fn () => $insert($other->id, $foreignWallet->id))->toThrow(QueryException::class)
        ->and(TransactionEntry::query()->where('transaction_id', $transaction->id)->count())->toBe(1);
});

it('rejects in the database an entry in a wallet of another currency and any change to an entry', function () {
    $user = flowtUser();
    $transaction = flowtPosted($user, 'income', 100, [flowtWallet($user)->id => 100]);
    $dollars = flowtWallet($user, ['currency' => 'USD']);

    expect(fn () => DB::transaction(fn () => TransactionEntry::query()->create([
        'transaction_id' => $transaction->id, 'user_id' => $user->id, 'wallet_id' => $dollars->id, 'amount_minor' => 50,
    ])))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('flowt_transaction_entries')->where('transaction_id', $transaction->id)->update(['amount_minor' => 999])))
        ->toThrow(QueryException::class)
        ->and(app(WalletBalances::class)->forUser($user->id))->toHaveCount(1);
});

it('adds exact amounts and refuses to return a rounded total', function () {
    expect(WalletBalances::sum([1, 2, 3]))->toBe(6)
        ->and(WalletBalances::sum([PHP_INT_MAX - 1, 1]))->toBe(PHP_INT_MAX)
        ->and(fn () => WalletBalances::sum([PHP_INT_MAX, 1]))->toThrow(OverflowException::class);
});

it('keeps the order of active wallets without gaps when creating after archiving', function () {
    $user = flowtUser();
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);

    $first = $this->postJson('/api/v1/flowt/wallets', ['name' => 'A'])->assertCreated()->json('data.id');
    $second = $this->postJson('/api/v1/flowt/wallets', ['name' => 'B'])->assertCreated()->json('data.id');
    $this->patchJson('/api/v1/flowt/wallets/'.$second, ['is_active' => false])->assertOk();
    $third = $this->postJson('/api/v1/flowt/wallets', ['name' => 'C'])->assertCreated()->json('data.id');

    expect(Wallet::query()->whereIn('id', [$first, $third])->orderBy('sort_order')->pluck('sort_order')->all())->toBe([0, 1]);
});

it('posts an automatic income that touches more than twenty wallets plus a lender', function () {
    $user = flowtUser();
    $lender = flowtWallet($user, ['name' => 'Metálico', 'wallet_type' => 'cash', 'sort_order' => 99]);
    $borrower = null;
    for ($index = 0; $index < 21; $index++) {
        $wallet = flowtWallet($user, ['name' => "Fija {$index}", 'allocation_type' => 'fixed', 'fixed_allocation_minor' => 100, 'sort_order' => $index]);
        $borrower ??= $wallet;
    }
    $loan = flowtPosted($user, 'transfer', 50, [$lender->id => -50, $borrower->id => 50]);
    WalletDebtEntry::query()->create([
        'user_id' => $user->id, 'borrower_wallet_id' => $borrower->id, 'lender_wallet_id' => $lender->id,
        'transaction_id' => $loan->id, 'amount_minor' => 50,
    ]);
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);

    $response = $this->postJson('/api/v1/flowt/transactions', ['kind' => 'income', 'concept' => 'Ingreso grande', 'amount_minor' => 2_100])->assertCreated();

    expect($response->json('data.entries'))->toHaveCount(22)
        ->and(array_sum(array_column($response->json('data.entries'), 'amount_minor')))->toBe(2_100)
        ->and(app(WalletDebts::class)->forUser($user->id))->toBe([]);
});

it('still limits manual entries to twenty', function () {
    $user = flowtUser();
    $entries = [];
    for ($index = 0; $index < 21; $index++) {
        $entries[] = ['wallet_id' => flowtWallet($user, ['name' => "C {$index}"])->id, 'amount_minor' => 1];
    }
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);

    $this->postJson('/api/v1/flowt/transactions', ['kind' => 'income', 'concept' => 'Manual', 'amount_minor' => 21, 'entries' => $entries])
        ->assertUnprocessable()->assertJsonValidationErrors('entries');
});

it('limits how many compensations a transaction can hold', function () {
    config(['flowt.max_compensations_per_transaction' => 2]);
    $user = flowtUser();
    $wallet = flowtWallet($user);
    $income = flowtPosted($user, 'income', 1_000, [$wallet->id => 1_000]);
    $expenses = [];
    for ($index = 0; $index < 3; $index++) {
        $expenses[] = flowtPosted($user, 'expense', 10, [$wallet->id => -10]);
    }
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $url = '/api/v1/flowt/transactions/'.$income->id.'/compensations';

    $this->postJson($url, ['allocations' => [
        ['transaction_id' => $expenses[0]->id, 'amount_minor' => 5], ['transaction_id' => $expenses[1]->id, 'amount_minor' => 5],
    ]])->assertOk();
    // Ampliar un enlace existente no cuenta como uno nuevo; un tercero distinto supera el tope.
    $this->postJson($url, ['allocations' => [['transaction_id' => $expenses[0]->id, 'amount_minor' => 5]]])->assertOk();
    $this->postJson($url, ['allocations' => [['transaction_id' => $expenses[2]->id, 'amount_minor' => 5]]])->assertUnprocessable();

    expect(TransactionCompensation::query()->count())->toBe(2);
});
