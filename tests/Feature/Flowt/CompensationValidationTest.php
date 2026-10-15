<?php

use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\Models\TransactionCompensation;
use Flowt\Transactions\Models\TransactionEntry;
use Flowt\Wallets\WalletBalances;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Platform\Audit\Models\AuditEntry;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = flowtUser();
    $this->wallet = flowtWallet($this->owner);
    Auth::forgetGuards();
    $this->actingAs($this->owner, 'web')->withSession(['session_version' => $this->owner->session_version]);
});

it('rechaza cada asignación inválida sin cambiar filas saldos ni auditoría', function (string $case, string $field) {
    $expense = flowtPosted($this->owner, 'expense', 1000, [$this->wallet->id => -1000]);
    $income = flowtPosted($this->owner, 'income', 1000, [$this->wallet->id => 1000]);
    $existing = TransactionCompensation::query()->create([
        'user_id' => $this->owner->id, 'income_transaction_id' => $income->id,
        'expense_transaction_id' => $expense->id, 'amount_minor' => 100,
    ]);
    $another = flowtPosted($this->owner, 'income', 1000, [$this->wallet->id => 1000]);
    $target = $income;
    $base = $expense;
    switch ($case) {
        case 'same-kind':
            $target = flowtPosted($this->owner, 'expense', 1000, [$this->wallet->id => -1000]);
            break;
        case 'transfer-other':
        case 'transfer-base':
            $wallet = flowtWallet($this->owner);
            $transfer = flowtPosted($this->owner, 'transfer', 1000, [$this->wallet->id => -1000, $wallet->id => 1000]);
            $case === 'transfer-other' ? $target = $transfer : $base = $transfer;
            break;
        case 'adjustment':
            $target = flowtPosted($this->owner, 'adjustment', 1000, [$this->wallet->id => 1000]);
            break;
        case 'voided-other':
            $this->postJson('/api/v1/flowt/transactions/'.$income->id.'/void')->assertOk();
            break;
        case 'voided-base':
            $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/void')->assertOk();
            break;
        case 'pending-other':
            $target = flowtPosted($this->owner, 'income', 1000, [$this->wallet->id => 1000], ['status' => 'pending']);
            break;
        case 'currency':
            $wallet = flowtWallet($this->owner, ['currency' => 'USD']);
            $target = flowtPosted($this->owner, 'income', 1000, [$wallet->id => 1000], ['currency' => 'USD']);
            break;
        case 'self':
            $target = $expense;
            break;
    }
    $allocations = [
        ['transaction_id' => $another->id, 'amount_minor' => 1],
        ['transaction_id' => $target->id, 'amount_minor' => 100],
    ];
    switch ($case) {
        case 'duplicate':
            $allocations[1]['transaction_id'] = strtoupper($another->id);
            break;
        case 'zero':
            $allocations[1]['amount_minor'] = 0;
            break;
        case 'negative':
            $allocations[1]['amount_minor'] = -1;
            break;
        case 'decimal':
            $allocations[1]['amount_minor'] = 1.5;
            break;
        case 'integer-float':
            $allocations[1]['amount_minor'] = 1.0;
            break;
        case 'string':
            $allocations[1]['amount_minor'] = '100';
            break;
        case 'boolean':
            $allocations[1]['amount_minor'] = true;
            break;
        case 'other-available':
            $allocations[1]['amount_minor'] = 901;
            break;
        case 'base-total':
            $allocations[0]['amount_minor'] = 500;
            $allocations[1]['amount_minor'] = 401;
            break;
        case 'over-20':
            $allocations = [];
            for ($index = 0; $index < 21; $index++) {
                $movement = flowtPosted($this->owner, 'income', 1, [$this->wallet->id => 1]);
                $allocations[] = ['transaction_id' => $movement->id, 'amount_minor' => 1];
            }
            break;
        case 'empty':
            $allocations = [];
            break;
    }
    $beforeLink = $existing->fresh()->getAttributes();
    $before = Transaction::query()->orderBy('id')->get()->map(fn (Transaction $transaction): array => $transaction->fresh()->getAttributes())->all();
    $entries = TransactionEntry::query()->get()->toArray();
    $balances = app(WalletBalances::class)->forUser($this->owner->id);
    $auditCount = AuditEntry::query()->count();
    $this->call('POST', '/api/v1/flowt/transactions/'.$base->id.'/compensations', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
    ], json_encode(['allocations' => $allocations], JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR))
        ->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(TransactionCompensation::query()->count())->toBe(1)->and($existing->fresh()->getAttributes())->toEqual($beforeLink)
        ->and(Transaction::query()->orderBy('id')->get()->map(fn (Transaction $transaction): array => $transaction->fresh()->getAttributes())->all())->toEqual($before)
        ->and(TransactionEntry::query()->get()->toArray())->toEqual($entries)
        ->and(app(WalletBalances::class)->forUser($this->owner->id))->toEqual($balances)
        ->and(AuditEntry::query()->count())->toBe($auditCount);
})->with([
    ['same-kind', 'allocations.1.transaction_id'], ['transfer-other', 'allocations.1.transaction_id'],
    ['transfer-base', 'transaction'], ['adjustment', 'allocations.1.transaction_id'],
    ['voided-other', 'allocations.1.transaction_id'], ['voided-base', 'transaction'],
    ['pending-other', 'allocations.1.transaction_id'], ['currency', 'allocations.1.transaction_id'],
    ['duplicate', 'allocations.1.transaction_id'], ['zero', 'allocations.1.amount_minor'],
    ['negative', 'allocations.1.amount_minor'], ['decimal', 'allocations.1.amount_minor'],
    ['integer-float', 'allocations.1.amount_minor'], ['string', 'allocations.1.amount_minor'],
    ['boolean', 'allocations.1.amount_minor'], ['other-available', 'allocations.1.amount_minor'],
    ['base-total', 'allocations'], ['over-20', 'allocations'], ['empty', 'allocations'],
    ['self', 'allocations.1.transaction_id'],
]);

it('acepta el límite de veinte asignaciones en una única operación', function () {
    $expense = flowtPosted($this->owner, 'expense', 20, [$this->wallet->id => -20]);
    $allocations = [];
    for ($index = 0; $index < 20; $index++) {
        $income = flowtPosted($this->owner, 'income', 1, [$this->wallet->id => 1]);
        $allocations[] = ['transaction_id' => $income->id, 'amount_minor' => 1];
    }
    $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/compensations', ['allocations' => $allocations])
        ->assertOk()->assertJsonPath('data.compensated_minor', 20)->assertJsonPath('data.net_amount_minor', 0)->assertJsonCount(20, 'data.compensations');
    expect(TransactionCompensation::query()->count())->toBe(20)
        ->and(AuditEntry::query()->where('action', 'flowt.transaction.compensated')->count())->toBe(1);
});

it('rechaza un incremento cuando el par ya ha agotado su disponible', function () {
    $expense = flowtPosted($this->owner, 'expense', 100, [$this->wallet->id => -100]);
    $income = flowtPosted($this->owner, 'income', 100, [$this->wallet->id => 100]);
    $path = '/api/v1/flowt/transactions/'.$expense->id.'/compensations';
    $this->postJson($path, ['allocations' => [['transaction_id' => $income->id, 'amount_minor' => 100]]])->assertOk();
    $link = TransactionCompensation::query()->first();
    $before = $link->fresh()->getAttributes();
    $this->postJson($path, ['allocations' => [['transaction_id' => $income->id, 'amount_minor' => 1]]])
        ->assertUnprocessable()->assertJsonValidationErrors('allocations.0.amount_minor');
    expect($link->fresh()->getAttributes())->toEqual($before)
        ->and(AuditEntry::query()->where('action', 'flowt.transaction.compensated')->count())->toBe(1);
});
