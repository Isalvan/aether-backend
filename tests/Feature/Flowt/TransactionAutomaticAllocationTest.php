<?php

use Flowt\Transactions\Actions\AllocateAutomatically;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\WalletBalances;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = flowtUser();
    Auth::forgetGuards();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => $this->user->session_version]);
});

/** @return array<string, int> Nombre de cartera => importe con signo del asiento. */
function allocationOf(array $response): array
{
    return collect($response['data']['entries'])->mapWithKeys(fn (array $entry) => [$entry['wallet_name'] => $entry['amount_minor']])->all();
}

it('distributes an income without wallet: fixed first, then percentages, and the rest to the remainder wallet', function () {
    flowtWallet($this->user, ['name' => 'Principal', 'wallet_type' => 'primary', 'allocation_type' => 'remainder', 'sort_order' => 0]);
    flowtWallet($this->user, ['name' => 'Suscripciones', 'wallet_type' => 'subscriptions', 'allocation_type' => 'fixed', 'fixed_allocation_minor' => 5_000, 'sort_order' => 1]);
    flowtWallet($this->user, ['name' => 'Ahorro', 'allocation_type' => 'percentage', 'allocation_basis_points' => 1_250, 'sort_order' => 2]);
    flowtWallet($this->user, ['name' => 'Viajes', 'allocation_type' => 'percentage', 'allocation_basis_points' => 1_000, 'sort_order' => 3]);
    flowtWallet($this->user, ['name' => 'Sin aportación', 'sort_order' => 4]);

    $response = $this->postJson('/api/v1/flowt/transactions', ['kind' => 'income', 'concept' => 'Nómina', 'amount_minor' => 150_000])
        ->assertCreated()->json();

    // 50,00 fijos; 12,5 % y 10 % de 1.500,00; el resto a la principal.
    expect(allocationOf($response))->toEqualCanonicalizing([
        'Suscripciones' => 5_000, 'Ahorro' => 18_750, 'Viajes' => 15_000, 'Principal' => 111_250,
    ])->and(array_sum(allocationOf($response)))->toBe(150_000);
});

it('caps a wallet at its goal and sends the overflow to the remainder wallet', function () {
    $main = flowtWallet($this->user, ['name' => 'Principal', 'wallet_type' => 'primary', 'allocation_type' => 'remainder']);
    $capped = flowtWallet($this->user, ['name' => 'Fondo', 'allocation_type' => 'percentage', 'allocation_basis_points' => 5_000, 'goal_amount_minor' => 100_000, 'cap_at_goal' => true, 'sort_order' => 1]);
    flowtPosted($this->user, 'income', 90_000, [$capped->id => 90_000]);

    $first = $this->postJson('/api/v1/flowt/transactions', ['kind' => 'income', 'concept' => 'Ingreso', 'amount_minor' => 100_000])->assertCreated()->json();
    $second = $this->postJson('/api/v1/flowt/transactions', ['kind' => 'income', 'concept' => 'Otro', 'amount_minor' => 100_000])->assertCreated()->json();

    // Le corresponderían 500,00 pero solo le caben 100,00; ya lleno, no recibe nada.
    expect(allocationOf($first))->toEqualCanonicalizing(['Fondo' => 10_000, 'Principal' => 90_000])
        ->and(allocationOf($second))->toBe(['Principal' => 100_000])
        ->and(app(WalletBalances::class)->forWallet($this->user->id, $capped->id))->toBe(100_000)
        ->and(app(WalletBalances::class)->forWallet($this->user->id, $main->id))->toBe(190_000);
});

it('gives the subscriptions wallet its fixed amount even above its capped goal', function () {
    flowtWallet($this->user, ['name' => 'Principal', 'wallet_type' => 'primary', 'allocation_type' => 'remainder']);
    $subscriptions = flowtWallet($this->user, ['name' => 'Suscripciones', 'wallet_type' => 'subscriptions', 'allocation_type' => 'fixed', 'fixed_allocation_minor' => 5_000, 'goal_amount_minor' => 6_000, 'cap_at_goal' => true, 'sort_order' => 1]);
    flowtPosted($this->user, 'income', 6_000, [$subscriptions->id => 6_000]);

    $response = $this->postJson('/api/v1/flowt/transactions', ['kind' => 'income', 'concept' => 'Ingreso', 'amount_minor' => 20_000])->assertCreated()->json();

    expect(allocationOf($response))->toEqualCanonicalizing(['Suscripciones' => 5_000, 'Principal' => 15_000]);
});

it('never allocates more than the income when fixed amounts exceed it', function () {
    flowtWallet($this->user, ['name' => 'A', 'allocation_type' => 'fixed', 'fixed_allocation_minor' => 7_000, 'sort_order' => 0]);
    flowtWallet($this->user, ['name' => 'B', 'allocation_type' => 'fixed', 'fixed_allocation_minor' => 7_000, 'sort_order' => 1]);
    flowtWallet($this->user, ['name' => 'C', 'allocation_type' => 'percentage', 'allocation_basis_points' => 5_000, 'sort_order' => 2]);

    $response = $this->postJson('/api/v1/flowt/transactions', ['kind' => 'income', 'concept' => 'Poco', 'amount_minor' => 10_000])->assertCreated()->json();

    expect(allocationOf($response))->toEqualCanonicalizing(['A' => 7_000, 'B' => 3_000]);
});

it('falls back to the primary wallet, then to the first one, when no wallet takes the remainder', function () {
    flowtWallet($this->user, ['name' => 'Primera', 'sort_order' => 0]);
    $response = $this->postJson('/api/v1/flowt/transactions', ['kind' => 'income', 'concept' => 'Uno', 'amount_minor' => 1_000])->assertCreated()->json();
    expect(allocationOf($response))->toBe(['Primera' => 1_000]);

    flowtWallet($this->user, ['name' => 'Principal', 'wallet_type' => 'primary', 'sort_order' => 1]);
    $response = $this->postJson('/api/v1/flowt/transactions', ['kind' => 'income', 'concept' => 'Dos', 'amount_minor' => 1_000])->assertCreated()->json();
    expect(allocationOf($response))->toBe(['Principal' => 1_000]);
});

it('sends an expense without wallet to the primary wallet and ignores cash and archived wallets', function () {
    flowtWallet($this->user, ['name' => 'Metálico', 'wallet_type' => 'cash', 'sort_order' => 0]);
    flowtWallet($this->user, ['name' => 'Archivada', 'wallet_type' => 'primary', 'is_active' => false, 'sort_order' => 1]);
    flowtWallet($this->user, ['name' => 'Resto', 'allocation_type' => 'remainder', 'sort_order' => 2]);
    flowtWallet($this->user, ['name' => 'Principal', 'wallet_type' => 'primary', 'sort_order' => 3]);

    $expense = $this->postJson('/api/v1/flowt/transactions', ['kind' => 'expense', 'concept' => 'Compra', 'amount_minor' => 4_235])->assertCreated()->json();
    $income = $this->postJson('/api/v1/flowt/transactions', ['kind' => 'income', 'concept' => 'Cobro', 'amount_minor' => 1_000])->assertCreated()->json();

    expect(allocationOf($expense))->toBe(['Principal' => -4_235])
        ->and(allocationOf($income))->toBe(['Resto' => 1_000]);
});

it('rejects an automatic movement when there is no usable wallet or the percentages exceed 100 %', function () {
    flowtWallet($this->user, ['name' => 'Metálico', 'wallet_type' => 'cash']);
    $this->postJson('/api/v1/flowt/transactions', ['kind' => 'income', 'concept' => 'Nada', 'amount_minor' => 1_000])
        ->assertUnprocessable()->assertJsonValidationErrors('wallet_id');

    flowtWallet($this->user, ['name' => 'A', 'allocation_type' => 'percentage', 'allocation_basis_points' => 6_000]);
    flowtWallet($this->user, ['name' => 'B', 'allocation_type' => 'percentage', 'allocation_basis_points' => 4_001]);
    $this->postJson('/api/v1/flowt/transactions', ['kind' => 'income', 'concept' => 'Demasiado', 'amount_minor' => 1_000])
        ->assertUnprocessable()->assertJsonValidationErrors('wallet_id');

    expect(Transaction::query()->count())->toBe(0);
});

it('never uses the wallets of another account', function () {
    $other = flowtUser();
    flowtWallet($other, ['name' => 'Ajena', 'wallet_type' => 'primary', 'allocation_type' => 'remainder']);

    $this->postJson('/api/v1/flowt/transactions', ['kind' => 'income', 'concept' => 'Mío', 'amount_minor' => 1_000])
        ->assertUnprocessable()->assertJsonValidationErrors('wallet_id');

    expect(app(WalletBalances::class)->forUser($other->id))->toBe([]);
});

it('rounds a percentage half up to the cent exactly like the current application', function (int $amount, int $basisPoints, int $expected) {
    expect(AllocateAutomatically::percentOf($amount, $basisPoints))->toBe($expected);
})->with([
    '12,5 % de 1.500,00' => [150_000, 1_250, 18_750],
    '10 % de 0,05 (medio céntimo sube)' => [5, 1_000, 1],
    '10 % de 0,04' => [4, 1_000, 0],
    '33,33 % de 100,00' => [10_000, 3_333, 3_333],
    '12,5 % de 0,04 (medio céntimo exacto sube)' => [4, 1_250, 1],
    '0 %' => [150_000, 0, 0],
    '100 %' => [123_457, 10_000, 123_457],
    'importe máximo' => [1_000_000_000_000, 10_000, 1_000_000_000_000],
]);
