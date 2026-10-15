<?php

use Flowt\Transactions\Models\FinancialAccount;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\WalletBalances;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = flowtUser();
    $this->wallet = flowtWallet($this->user);
    Auth::forgetGuards();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => $this->user->session_version]);
});

it('asigna cambia y retira el banco como dato descriptivo conservando los asientos', function () {
    $first = FinancialAccount::query()->create(['user_id' => $this->user->id, 'name' => 'Primero', 'currency' => 'EUR']);
    $second = FinancialAccount::query()->create(['user_id' => $this->user->id, 'name' => 'Segundo', 'currency' => 'EUR']);
    $id = $this->postJson('/api/v1/flowt/transactions', [
        'kind' => 'expense', 'amount_minor' => 125, 'concept' => 'Compra', 'wallet_id' => $this->wallet->id,
        'financial_account_id' => strtoupper($first->id),
    ])->assertCreated()->assertJsonPath('data.financial_account', ['id' => $first->id, 'name' => 'Primero'])
        ->assertJsonPath('data.original_concept', null)->json('data.id');
    $transaction = Transaction::query()->findOrFail($id);
    $entries = $transaction->entries()->get()->map(fn ($entry): array => $entry->fresh()->getAttributes())->all();
    foreach ([$second->id, null] as $bankId) {
        $this->patchJson('/api/v1/flowt/transactions/'.$id, ['financial_account_id' => $bankId])->assertOk();
        expect($transaction->fresh()->financial_account_id)->toBe($bankId)
            ->and($transaction->fresh()->status)->toBe('posted')
            ->and($transaction->entries()->get()->map(fn ($entry): array => $entry->fresh()->getAttributes())->all())->toEqual($entries)
            ->and(app(WalletBalances::class)->forWallet($this->user->id, $this->wallet->id))->toBe(-125);
    }
    $this->getJson('/api/v1/flowt/transactions/'.$id)->assertOk()->assertJsonPath('data.financial_account', null);
});

it('rechaza bancos ajenos inactivos eliminados e inexistentes en altas y ediciones', function (string $case, string $role) {
    $this->user->update(['role' => $role]);
    $other = flowtUser();
    $bank = FinancialAccount::query()->create(['user_id' => $case === 'foreign' ? $other->id : $this->user->id,
        'name' => 'Banco', 'currency' => 'EUR', 'is_active' => $case !== 'inactive']);
    if ($case === 'deleted') {
        $bank->delete();
    }
    $bankId = $case === 'missing' ? (string) Str::uuid7() : $bank->id;
    $original = flowtPosted($this->user, 'income', 1, [$this->wallet->id => 1]);
    $before = $original->fresh()->getAttributes();
    $this->postJson('/api/v1/flowt/transactions', ['kind' => 'income', 'concept' => 'Ingreso', 'amount_minor' => 100,
        'wallet_id' => $this->wallet->id, 'financial_account_id' => $bankId])->assertUnprocessable()->assertJsonValidationErrors('financial_account_id');
    $this->patchJson('/api/v1/flowt/transactions/'.$original->id, ['financial_account_id' => $bankId])->assertUnprocessable()->assertJsonValidationErrors('financial_account_id');
    expect(Transaction::query()->where('user_id', $this->user->id)->count())->toBe(1)
        ->and($original->fresh()->getAttributes())->toEqual($before);
})->with(['foreign', 'inactive', 'deleted', 'missing'])->with(['user', 'admin']);

it('filtra por banco o ninguno sin revelar movimientos de otras cuentas', function () {
    $bank = FinancialAccount::query()->create(['user_id' => $this->user->id, 'name' => 'Propio', 'currency' => 'EUR']);
    $linked = flowtPosted($this->user, 'income', 1, [$this->wallet->id => 1], ['financial_account_id' => $bank->id, 'original_concept' => 'Original sintético']);
    $none = flowtPosted($this->user, 'income', 1, [$this->wallet->id => 1]);
    $other = flowtUser();
    $foreign = FinancialAccount::query()->create(['user_id' => $other->id, 'name' => 'Ajeno', 'currency' => 'EUR']);
    $otherWallet = flowtWallet($other);
    flowtPosted($other, 'income', 1, [$otherWallet->id => 1], ['financial_account_id' => $foreign->id]);
    $this->getJson('/api/v1/flowt/transactions?financial_account_id='.strtoupper($bank->id))->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $linked->id)->assertJsonPath('data.0.original_concept', 'Original sintético');
    $this->getJson('/api/v1/flowt/transactions?financial_account_id=none')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $none->id);
    $this->getJson('/api/v1/flowt/transactions?financial_account_id='.$foreign->id)->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/flowt/transactions?financial_account_id=invalid')->assertUnprocessable()->assertJsonValidationErrors('financial_account_id');
});

it('pagina hasta quinientos movimientos con bancos cargados en lote', function () {
    $banks = [];
    for ($index = 0; $index < 5; $index++) {
        $banks[] = FinancialAccount::query()->create(['user_id' => $this->user->id, 'name' => 'Banco '.$index, 'currency' => 'EUR']);
    }
    for ($index = 0; $index < 501; $index++) {
        flowtPosted($this->user, 'income', 1, [$this->wallet->id => 1], ['financial_account_id' => $banks[$index % 5]->id]);
    }
    $queries = [];
    $active = true;
    DB::listen(function (QueryExecuted $query) use (&$queries, &$active): void {
        if ($active && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'flowt_')) {
            $queries[] = strtolower($query->sql);
        }
    });
    try {
        $this->getJson('/api/v1/flowt/transactions?per_page=500')->assertOk()->assertJsonCount(500, 'data')
            ->assertJsonPath('meta.per_page', 500)->assertJsonPath('meta.total', 501);
    } finally {
        $active = false;
    }
    expect(count($queries))->toBeLessThanOrEqual(9)
        ->and(count(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "flowt_financial_accounts"'))))->toBe(1);
    $this->getJson('/api/v1/flowt/transactions?per_page=500&page=2')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/flowt/transactions?per_page=501')->assertUnprocessable()->assertJsonValidationErrors('per_page');
});
