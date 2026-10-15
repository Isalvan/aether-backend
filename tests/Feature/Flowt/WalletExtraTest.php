<?php

use Flowt\Categories\Models\Category;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\Models\WalletExtraApplication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Platform\Accounts\Models\UserPreference;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = flowtUser();
    $this->main = flowtWallet($this->user, ['allocation_type' => 'remainder']);
    $this->extra = flowtWallet($this->user, ['extra_allocation_minor' => 125, 'extra_allocation_months' => [10]]);
    Auth::forgetGuards();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => $this->user->session_version]);
});

it('reconoce la nómina por categoría del sistema o palabra completa normalizada y solo en el mes configurado', function (string $concept, ?string $category, string $date, bool $applies) {
    $categoryId = match ($category) {
        'salary' => Category::query()->whereNull('user_id')->where('code', 'nomina')->sole()->id,
        'other' => Category::query()->whereNull('user_id')->where('code', 'ventas')->sole()->id,
        'custom' => Category::query()->create(['user_id' => $this->user->id, 'label' => 'Nómina propia', 'kind' => 'income'])->id,
        default => null,
    };
    $income = $this->postJson('/api/v1/flowt/transactions', ['kind' => 'income', 'concept' => $concept, 'amount_minor' => 500,
        'category_id' => $categoryId, 'occurred_at' => $date])->assertCreated()->json('data.id');
    $expected = $applies ? [$this->extra->id => 125, $this->main->id => 375] : [$this->main->id => 500];
    expect(Transaction::query()->findOrFail($income)->entries()->pluck('amount_minor', 'wallet_id')->all())->toEqual($expected)
        ->and(WalletExtraApplication::query()->count())->toBe($applies ? 1 : 0);
})->with([
    ['Concepto cualquiera', 'salary', '2026-10-01T12:00:00Z', true],
    ['Nómina octubre', null, '2026-10-01T12:00:00Z', true],
    ['SALARIO', null, '2026-10-01T12:00:00Z', true],
    ['sueldo', null, '2026-10-01T12:00:00Z', true],
    ['Pago: sueldo.', null, '2026-10-01T12:00:00Z', true],
    ['Nómina octubre', 'other', '2026-10-01T12:00:00Z', false],
    ['SALARIO', 'custom', '2026-10-01T12:00:00Z', false],
    ['sueldos', null, '2026-10-01T12:00:00Z', false],
    ['nominal', null, '2026-10-01T12:00:00Z', false],
    ['presueldo', null, '2026-10-01T12:00:00Z', false],
    ['Ingreso', null, '2026-10-01T12:00:00Z', false],
    ['Nómina septiembre', null, '2026-09-01T12:00:00Z', false],
]);

it('no repite la extra en el mismo mes y la vuelve a aplicar tras anular el movimiento original', function () {
    $body = ['kind' => 'income', 'concept' => 'Nómina octubre', 'amount_minor' => 500, 'occurred_at' => '2026-10-01T12:00:00Z'];
    $first = $this->postJson('/api/v1/flowt/transactions', $body)->assertCreated()->json('data.id');
    $second = $this->postJson('/api/v1/flowt/transactions', $body)->assertCreated()->json('data.id');
    expect(Transaction::query()->findOrFail($second)->entries()->pluck('amount_minor', 'wallet_id')->all())->toEqual([$this->main->id => 500]);
    $this->postJson('/api/v1/flowt/transactions/'.$first.'/void')->assertOk();
    $third = $this->postJson('/api/v1/flowt/transactions', $body)->assertCreated()->json('data.id');
    expect(Transaction::query()->findOrFail($third)->entries()->pluck('amount_minor', 'wallet_id')->all())->toEqual([$this->extra->id => 125, $this->main->id => 375])
        ->and(WalletExtraApplication::query()->count())->toBe(2)
        ->and(WalletExtraApplication::query()->pluck('month')->all())->toBe(['2026-10', '2026-10']);
});

it('respeta el objetivo y no marca una extra que no llegó a aplicarse', function () {
    $this->extra->update(['goal_amount_minor' => 40, 'cap_at_goal' => true]);
    $body = ['kind' => 'income', 'concept' => 'Nómina', 'amount_minor' => 500, 'occurred_at' => '2026-10-01T12:00:00Z'];
    $first = $this->postJson('/api/v1/flowt/transactions', $body)->assertCreated()->json('data.id');
    expect(Transaction::query()->findOrFail($first)->entries()->pluck('amount_minor', 'wallet_id')->all())->toEqual([$this->extra->id => 40, $this->main->id => 460]);
    $second = $this->postJson('/api/v1/flowt/transactions', [...$body, 'occurred_at' => '2025-10-01T12:00:00Z'])->assertCreated()->json('data.id');
    expect(Transaction::query()->findOrFail($second)->entries()->pluck('amount_minor', 'wallet_id')->all())->toEqual([$this->main->id => 500])
        ->and(WalletExtraApplication::query()->count())->toBe(1);
});

it('calcula el mes de la fecha del movimiento en la zona horaria de la cuenta', function (string $timezone, bool $applies) {
    UserPreference::query()->create(['user_id' => $this->user->id, 'timezone' => $timezone]);
    $this->extra->update(['extra_allocation_months' => [2]]);
    $income = $this->postJson('/api/v1/flowt/transactions', ['kind' => 'income', 'concept' => 'Nómina', 'amount_minor' => 500,
        'occurred_at' => '2026-01-31T23:30:00Z'])->assertCreated()->json('data.id');
    expect(WalletExtraApplication::query()->count())->toBe($applies ? 1 : 0);
    if ($applies) {
        expect(WalletExtraApplication::query()->sole()->month)->toBe('2026-02');
    } else {
        expect(Transaction::query()->findOrFail($income)->entries()->pluck('amount_minor', 'wallet_id')->all())->toEqual([$this->main->id => 500]);
    }
})->with([['Europe/Madrid', true], ['UTC', false]]);

it('reparte fijas antes de extras, extras antes de porcentajes y resto al final cuando no alcanza para todo', function (int $income, int $fixedShare, int $extraShare, int $percentageShare, int $remainderShare) {
    $fixed = flowtWallet($this->user, ['allocation_type' => 'fixed', 'fixed_allocation_minor' => 60, 'sort_order' => 10]);
    $this->extra->update(['extra_allocation_minor' => 30, 'sort_order' => 9]);
    $percentage = flowtWallet($this->user, ['allocation_type' => 'percentage', 'allocation_basis_points' => 5000, 'sort_order' => 8]);
    $response = $this->postJson('/api/v1/flowt/transactions', ['kind' => 'income', 'concept' => 'Nómina', 'amount_minor' => $income,
        'occurred_at' => '2026-10-01T12:00:00Z'])->assertCreated();
    $expected = array_filter([$fixed->id => $fixedShare, $this->extra->id => $extraShare, $percentage->id => $percentageShare, $this->main->id => $remainderShare]);
    expect(Transaction::query()->findOrFail($response->json('data.id'))->entries()->pluck('amount_minor', 'wallet_id')->all())->toEqual($expected)
        ->and(WalletExtraApplication::query()->count())->toBe($extraShare > 0 ? 1 : 0);
})->with([[50, 50, 0, 0, 0], [80, 60, 20, 0, 0], [100, 60, 30, 10, 0], [200, 60, 30, 100, 10]]);

it('una aplicación de otra cuenta no impide la extra propia', function () {
    $other = flowtUser();
    $wallet = flowtWallet($other, ['extra_allocation_minor' => 125, 'extra_allocation_months' => [10]]);
    $transaction = flowtPosted($other, 'income', 125, [$wallet->id => 125]);
    WalletExtraApplication::query()->create(['user_id' => $other->id, 'wallet_id' => $wallet->id, 'month' => '2026-10', 'transaction_id' => $transaction->id]);
    $income = $this->postJson('/api/v1/flowt/transactions', ['kind' => 'income', 'concept' => 'Nómina', 'amount_minor' => 500,
        'occurred_at' => '2026-10-01T12:00:00Z'])->assertCreated()->json('data.id');
    expect(WalletExtraApplication::query()->where('transaction_id', $income)->sole()->wallet_id)->toBe($this->extra->id);
});

it('permite una nueva extra en el mismo mes de otro año', function () {
    foreach (['2025-10-01T12:00:00Z', '2026-10-01T12:00:00Z'] as $date) {
        $this->postJson('/api/v1/flowt/transactions', ['kind' => 'income', 'concept' => 'Nómina', 'amount_minor' => 500, 'occurred_at' => $date])->assertCreated();
    }
    expect(WalletExtraApplication::query()->where('wallet_id', $this->extra->id)->pluck('month')->all())->toBe(['2025-10', '2026-10']);
});
