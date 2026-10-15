<?php

use Flowt\Categories\Models\Category;
use Flowt\Transactions\Actions\PostTransaction;
use Flowt\Transactions\Exceptions\EntriesDoNotBalance;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\Models\Wallet;
use Flowt\Wallets\WalletBalances;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('rebuilds balances from posted entries and ignores voided transactions', function () {
    $user = flowtUser();
    $main = flowtWallet($user, ['name' => 'Principal']);
    $savings = flowtWallet($user, ['name' => 'Ahorro']);
    $empty = flowtWallet($user, ['name' => 'Vacía']);

    flowtPosted($user, 'income', 150_000, [$main->id => 100_000, $savings->id => 50_000]);
    flowtPosted($user, 'expense', 1_250, [$main->id => -1_250]);
    flowtPosted($user, 'transfer', 20_000, [$main->id => -20_000, $savings->id => 20_000]);
    $voided = flowtPosted($user, 'expense', 99_999, [$main->id => -99_999]);
    $voided->status = Transaction::STATUS_VOIDED;
    $voided->voided_at = now();
    $voided->save();

    $balances = app(WalletBalances::class);

    expect($balances->forUser($user->id))->toEqualCanonicalizing([$main->id => 78_750, $savings->id => 70_000])
        ->and($balances->forWallet($user->id, $main->id))->toBe(78_750)
        ->and($balances->forWallet($user->id, $empty->id))->toBe(0)
        ->and($balances->hasHistory($main->id))->toBeTrue()
        ->and($balances->hasHistory($empty->id))->toBeFalse();
});

it('never mixes the balances of two accounts', function () {
    $alice = flowtUser();
    $bob = flowtUser();
    $aliceWallet = flowtWallet($alice);
    $bobWallet = flowtWallet($bob);
    flowtPosted($alice, 'income', 500, [$aliceWallet->id => 500]);
    flowtPosted($bob, 'income', 900, [$bobWallet->id => 900]);

    $balances = app(WalletBalances::class);

    expect($balances->forUser($alice->id))->toBe([$aliceWallet->id => 500])
        ->and($balances->forWallet($alice->id, $bobWallet->id))->toBe(0);
});

it('seeds the system categories and keeps them out of any account', function () {
    expect(Category::query()->whereNull('user_id')->where('kind', 'expense')->count())->toBe(11)
        ->and(Category::query()->whereNull('user_id')->where('kind', 'income')->count())->toBe(7)
        ->and(Category::query()->whereNull('user_id')->where('code', 'nomina')->firstOrFail()->isSystem())->toBeTrue();

    $user = flowtUser();
    $other = flowtUser();
    Category::query()->create(['user_id' => $other->id, 'label' => 'Ajena', 'kind' => 'expense']);

    expect(Category::query()->visibleTo($user->id)->count())->toBe(18);
});

it('enforces the wallet rules in the database', function (array $attributes) {
    $user = flowtUser();
    flowtWallet($user, ['wallet_type' => 'primary']);

    expect(fn () => DB::transaction(fn () => flowtWallet($user, $attributes)))->toThrow(QueryException::class);
})->with([
    'segunda principal activa' => [['wallet_type' => 'primary']],
    'tipo desconocido' => [['wallet_type' => 'otra']],
    'aportación fija sin importe' => [['allocation_type' => 'fixed']],
    'porcentaje fuera de rango' => [['allocation_type' => 'percentage', 'allocation_basis_points' => 10_001]],
    'resto con importe' => [['allocation_type' => 'remainder', 'fixed_allocation_minor' => 100]],
    'divisa en minúsculas' => [['currency' => 'eur']],
    'objetivo negativo' => [['goal_amount_minor' => -1]],
]);

it('allows a second primary wallet in another currency or once the first is archived', function () {
    $user = flowtUser();
    $first = flowtWallet($user, ['wallet_type' => 'primary']);
    flowtWallet($user, ['wallet_type' => 'primary', 'currency' => 'USD']);
    $first->update(['is_active' => false]);

    expect(flowtWallet($user, ['wallet_type' => 'primary']))->toBeInstanceOf(Wallet::class);
});

it('refuses to delete transactions and to change or delete entries', function () {
    $user = flowtUser();
    $wallet = flowtWallet($user);
    $transaction = flowtPosted($user, 'income', 100, [$wallet->id => 100]);
    $entry = $transaction->entries()->firstOrFail();

    expect(fn () => $transaction->delete())->toThrow(LogicException::class)
        ->and(fn () => $entry->delete())->toThrow(LogicException::class)
        ->and(fn () => $entry->update(['amount_minor' => 1]))->toThrow(LogicException::class);
});

it('rejects a zero entry and a negative headline amount in the database', function () {
    $user = flowtUser();
    $wallet = flowtWallet($user);

    expect(fn () => DB::transaction(fn () => flowtPosted($user, 'income', 100, [$wallet->id => 0])))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => flowtPosted($user, 'income', -1, [])))->toThrow(QueryException::class);
});

it('rejects a transfer whose entries cancel out but do not match the headline amount', function () {
    $user = flowtUser();
    $from = flowtWallet($user, ['name' => 'Origen']);
    $to = flowtWallet($user, ['name' => 'Destino']);

    $post = fn (int $amount) => app(PostTransaction::class)->execute($user->id, [
        'kind' => 'transfer', 'concept' => 'Traspaso', 'amount_minor' => $amount,
        'entries' => [['wallet_id' => $from->id, 'amount_minor' => -500], ['wallet_id' => $to->id, 'amount_minor' => 500]],
    ]);

    expect(fn () => $post(1_000))->toThrow(EntriesDoNotBalance::class)
        ->and(Transaction::query()->count())->toBe(0)
        ->and($post(500)->amount_minor)->toBe(500);
});
