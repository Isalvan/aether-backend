<?php

use Flowt\Transactions\Models\TransactionCompensation;
use Flowt\Transactions\Models\TransactionEntry;
use Flowt\Transactions\TransactionCompensations;
use Flowt\Wallets\WalletBalances;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Platform\Audit\Models\AuditEntry;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = flowtUser();
    $this->wallet = flowtWallet($this->owner);
    Auth::forgetGuards();
    $this->actingAs($this->owner, 'web')->withSession(['session_version' => $this->owner->session_version]);
});

it('compensa parcialmente y luego totalmente el mismo par desde ambos lados sin cambiar saldos', function () {
    $expense = flowtPosted($this->owner, 'expense', 1250, [$this->wallet->id => -1250], ['concept' => 'Compra compartida']);
    $income = flowtPosted($this->owner, 'income', 1250, [$this->wallet->id => 1250], ['concept' => 'Reembolso']);
    $beforeExpense = $expense->fresh()->getAttributes();
    $beforeIncome = $income->fresh()->getAttributes();
    $balances = app(WalletBalances::class)->forUser($this->owner->id);
    $entries = TransactionEntry::query()->get()->toArray();
    $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/compensations', [
        'allocations' => [['transaction_id' => $income->id, 'amount_minor' => 500]],
    ])->assertOk()->assertJsonPath('data.compensated_minor', 500)->assertJsonPath('data.net_amount_minor', 750)
        ->assertJsonCount(1, 'data.compensations')->assertJsonPath('data.compensations.0.amount_minor', 500);

    foreach ([$expense, $income] as $movement) {
        $other = $movement->id === $expense->id ? $income : $expense;
        $this->getJson('/api/v1/flowt/transactions/'.$movement->id)->assertOk()
            ->assertJsonPath('data.compensated_minor', 500)->assertJsonPath('data.net_amount_minor', 750)
            ->assertJsonPath('data.compensations.0.transaction_id', $other->id)
            ->assertJsonPath('data.compensations.0.concept', $other->concept)
            ->assertJsonPath('data.compensations.0.kind', $other->kind);
    }
    $list = collect($this->getJson('/api/v1/flowt/transactions')->assertOk()->json('data'))->keyBy('id');
    foreach ([$expense, $income] as $movement) {
        expect($list[$movement->id]['compensated_minor'])->toBe(500)
            ->and($list[$movement->id]['net_amount_minor'])->toBe(750)
            ->and($list[$movement->id]['compensations'][0]['amount_minor'])->toBe(500);
    }
    $this->postJson('/api/v1/flowt/transactions/'.$income->id.'/compensations', [
        'allocations' => [['transaction_id' => strtoupper($expense->id), 'amount_minor' => 750]],
    ])->assertOk()->assertJsonPath('data.compensated_minor', 1250)->assertJsonPath('data.net_amount_minor', 0)
        ->assertJsonCount(1, 'data.compensations')->assertJsonPath('data.compensations.0.amount_minor', 1250);
    $this->getJson('/api/v1/flowt/transactions/'.$expense->id)->assertOk()
        ->assertJsonPath('data.compensated_minor', 1250)->assertJsonPath('data.net_amount_minor', 0);

    expect(TransactionCompensation::query()->count())->toBe(1)
        ->and(TransactionCompensation::query()->first()->amount_minor)->toBe(1250)
        ->and(app(WalletBalances::class)->forUser($this->owner->id))->toEqual($balances)
        ->and(TransactionEntry::query()->get()->toArray())->toEqual($entries)
        ->and($expense->fresh()->getAttributes())->toEqual($beforeExpense)
        ->and($income->fresh()->getAttributes())->toEqual($beforeIncome);
});

it('permite varios ingresos sobre un gasto y un ingreso sobre varios gastos', function (string $baseKind) {
    $otherKind = $baseKind === 'expense' ? 'income' : 'expense';
    $baseSign = $baseKind === 'expense' ? -1 : 1;
    $base = flowtPosted($this->owner, $baseKind, 1000, [$this->wallet->id => $baseSign * 1000]);
    $first = flowtPosted($this->owner, $otherKind, 400, [$this->wallet->id => -$baseSign * 400], ['concept' => 'Primero']);
    $second = flowtPosted($this->owner, $otherKind, 800, [$this->wallet->id => -$baseSign * 800], ['concept' => 'Segundo']);
    $this->postJson('/api/v1/flowt/transactions/'.$base->id.'/compensations', [
        'allocations' => [['transaction_id' => $second->id, 'amount_minor' => 600], ['transaction_id' => $first->id, 'amount_minor' => 400]],
    ])->assertOk()->assertJsonPath('data.compensated_minor', 1000)->assertJsonPath('data.net_amount_minor', 0)->assertJsonCount(2, 'data.compensations');

    foreach ([[$base, 1000, 0, 2], [$first, 400, 0, 1], [$second, 600, 200, 1]] as [$movement, $compensated, $net, $links]) {
        $this->getJson('/api/v1/flowt/transactions/'.$movement->id)->assertOk()
            ->assertJsonPath('data.compensated_minor', $compensated)->assertJsonPath('data.net_amount_minor', $net)
            ->assertJsonCount($links, 'data.compensations');
    }
    $list = collect($this->getJson('/api/v1/flowt/transactions')->assertOk()->json('data'))->keyBy('id');
    expect($list[$base->id]['compensated_minor'])->toBe(1000)->and($list[$base->id]['net_amount_minor'])->toBe(0);
    $links = collect($list[$base->id]['compensations'])->keyBy('transaction_id');
    expect($links[$first->id])->toEqual(['transaction_id' => $first->id, 'concept' => 'Primero', 'kind' => $otherKind, 'amount_minor' => 400])
        ->and($links[$second->id])->toEqual(['transaction_id' => $second->id, 'concept' => 'Segundo', 'kind' => $otherKind, 'amount_minor' => 600]);
    foreach ([$first, $second] as $other) {
        expect($list[$other->id]['compensations'][0]['transaction_id'])->toBe($base->id)
            ->and($list[$other->id]['compensations'][0]['kind'])->toBe($baseKind);
    }
})->with(['expense', 'income']);

it('incluye los campos nuevos en store update void y transferencias', function () {
    $created = $this->postJson('/api/v1/flowt/transactions', [
        'kind' => 'expense', 'concept' => 'Compra', 'amount_minor' => 1000, 'wallet_id' => $this->wallet->id,
    ])->assertCreated()->assertJsonPath('data.compensated_minor', 0)->assertJsonPath('data.net_amount_minor', 1000)
        ->assertJsonPath('data.compensations', []);
    $id = $created->json('data.id');
    $income = flowtPosted($this->owner, 'income', 600, [$this->wallet->id => 600]);
    $this->postJson('/api/v1/flowt/transactions/'.$id.'/compensations', [
        'allocations' => [['transaction_id' => $income->id, 'amount_minor' => 600]],
    ])->assertOk();
    $this->patchJson('/api/v1/flowt/transactions/'.$id, ['concept' => 'Compra editada'])->assertOk()
        ->assertJsonPath('data.compensated_minor', 600)->assertJsonPath('data.net_amount_minor', 400)->assertJsonCount(1, 'data.compensations');
    $this->getJson('/api/v1/flowt/transactions/'.$income->id)->assertOk()->assertJsonPath('data.compensations.0.concept', 'Compra editada');
    $this->postJson('/api/v1/flowt/transactions/'.$id.'/void')->assertOk()->assertJsonPath('data.compensated_minor', 0)
        ->assertJsonPath('data.net_amount_minor', 1000)->assertJsonPath('data.compensations', []);
    $secondWallet = flowtWallet($this->owner);
    $transfer = $this->postJson('/api/v1/flowt/transactions', [
        'kind' => 'transfer', 'concept' => 'Traspaso', 'amount_minor' => 100,
        'from_wallet_id' => $this->wallet->id, 'to_wallet_id' => $secondWallet->id,
    ])->assertCreated()->assertJsonPath('data.compensated_minor', 0)->assertJsonPath('data.net_amount_minor', 100)
        ->assertJsonPath('data.compensations', []);
    $this->getJson('/api/v1/flowt/transactions/'.$transfer->json('data.id'))->assertOk()
        ->assertJsonPath('data.net_amount_minor', 100)->assertJsonPath('data.compensations', []);
});

it('al anular cualquiera de los lados recupera el disponible sin borrar la fila y permite reutilizarlo', function (string $voidedKind) {
    $expense = flowtPosted($this->owner, 'expense', 1000, [$this->wallet->id => -1000]);
    $income = flowtPosted($this->owner, 'income', 1000, [$this->wallet->id => 1000]);
    $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/compensations', [
        'allocations' => [['transaction_id' => $income->id, 'amount_minor' => 1000]],
    ])->assertOk();
    $link = TransactionCompensation::query()->first();
    $before = $link->fresh()->getAttributes();
    $voided = $voidedKind === 'income' ? $income : $expense;
    $remaining = $voidedKind === 'income' ? $expense : $income;
    $this->postJson('/api/v1/flowt/transactions/'.$voided->id.'/void')->assertOk()->assertJsonPath('data.compensations', []);
    foreach ([$income, $expense] as $movement) {
        $this->getJson('/api/v1/flowt/transactions/'.$movement->id)->assertOk()->assertJsonPath('data.compensated_minor', 0)
            ->assertJsonPath('data.net_amount_minor', 1000)->assertJsonPath('data.compensations', []);
    }
    $list = $this->getJson('/api/v1/flowt/transactions?status=all')->assertOk()->assertJsonCount(2, 'data')->json('data');
    foreach ($list as $resource) {
        expect($resource['compensated_minor'])->toBe(0)->and($resource['compensations'])->toBe([]);
    }
    expect($link->fresh()->getAttributes())->toEqual($before);
    $replacement = flowtPosted($this->owner, $voidedKind, 1000, [$this->wallet->id => $voidedKind === 'income' ? 1000 : -1000]);
    $this->postJson('/api/v1/flowt/transactions/'.$remaining->id.'/compensations', [
        'allocations' => [['transaction_id' => $replacement->id, 'amount_minor' => 1000]],
    ])->assertOk()->assertJsonPath('data.compensated_minor', 1000)->assertJsonPath('data.net_amount_minor', 0)
        ->assertJsonCount(1, 'data.compensations')->assertJsonPath('data.compensations.0.transaction_id', $replacement->id);
    expect(TransactionCompensation::query()->count())->toBe(2)->and($link->fresh()->getAttributes())->toEqual($before);
})->with(['income', 'expense']);

it('quita el enlace desde cualquiera de los lados y devuelve 404 si no existe', function (string $baseKind, bool $voided) {
    $expense = flowtPosted($this->owner, 'expense', 1000, [$this->wallet->id => -1000]);
    $income = flowtPosted($this->owner, 'income', 600, [$this->wallet->id => 600]);
    $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/compensations', [
        'allocations' => [['transaction_id' => $income->id, 'amount_minor' => 600]],
    ])->assertOk();
    if ($voided) {
        $this->postJson('/api/v1/flowt/transactions/'.$income->id.'/void')->assertOk();
    }
    $balances = app(WalletBalances::class)->forUser($this->owner->id);
    $base = $baseKind === 'income' ? $income : $expense;
    $other = $baseKind === 'income' ? $expense : $income;
    $path = '/api/v1/flowt/transactions/'.$base->id.'/compensations/'.$other->id;
    $this->deleteJson($path)->assertOk()->assertJsonPath('data.compensated_minor', 0)
        ->assertJsonPath('data.net_amount_minor', $base->amount_minor)->assertJsonPath('data.compensations', []);
    $this->getJson('/api/v1/flowt/transactions/'.$other->id)->assertOk()->assertJsonPath('data.compensated_minor', 0)->assertJsonPath('data.compensations', []);
    $auditCount = AuditEntry::query()->count();
    $this->deleteJson($path)->assertNotFound();
    expect(TransactionCompensation::query()->count())->toBe(0)->and(AuditEntry::query()->count())->toBe($auditCount)
        ->and(app(WalletBalances::class)->forUser($this->owner->id))->toEqual($balances);
})->with(['income', 'expense'])->with([false, true]);

it('audita crear y quitar con el movimiento de la ruta sin importes ni conceptos', function () {
    $expense = flowtPosted($this->owner, 'expense', 1000, [$this->wallet->id => -1000], ['concept' => 'Concepto privado']);
    $income = flowtPosted($this->owner, 'income', 600, [$this->wallet->id => 600], ['concept' => 'Otro concepto privado']);
    $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/compensations', [
        'allocations' => [['transaction_id' => $income->id, 'amount_minor' => 600]],
    ])->assertOk();
    $this->deleteJson('/api/v1/flowt/transactions/'.$income->id.'/compensations/'.$expense->id)->assertOk();
    foreach (['flowt.transaction.compensated' => $expense, 'flowt.transaction.compensation_removed' => $income] as $action => $target) {
        $audits = AuditEntry::query()->where('action', $action)->get();
        expect($audits)->toHaveCount(1);
        $audit = $audits->first();
        expect($audit->actor_user_id)->toBe($this->owner->id)->and($audit->target_id)->toBe($target->id)
            ->and($audit->target_type)->toBe($target->getMorphClass())->and($audit->metadata)->toBe([]);
        expect($audit->toJson())->not->toContain('Concepto privado', 'Otro concepto privado', 'amount_minor', 'concept');
    }
});

it('lee los enlaces del listado en una consulta por lote sin N+1 y sin coma flotante', function () {
    $movements = [];
    for ($index = 0; $index < 8; $index++) {
        $expense = flowtPosted($this->owner, 'expense', 1000000000000, [$this->wallet->id => -1000000000000]);
        $income = flowtPosted($this->owner, 'income', 1000000000000, [$this->wallet->id => 1000000000000]);
        TransactionCompensation::query()->create([
            'user_id' => $this->owner->id, 'income_transaction_id' => $income->id,
            'expense_transaction_id' => $expense->id, 'amount_minor' => 999999999999,
        ]);
        $movements[] = $expense;
        $movements[] = $income;
    }
    $queries = [];
    $active = true;
    DB::listen(function (QueryExecuted $query) use (&$queries, &$active): void {
        if ($active && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'from "flowt_transaction_compensations"')) {
            $queries[] = $query->sql;
        }
    });
    try {
        $data = app(TransactionCompensations::class)->forTransactions($this->owner->id, $movements);
        expect($queries)->toHaveCount(1);
        $queries = [];
        $list = $this->getJson('/api/v1/flowt/transactions')->assertOk()->assertJsonCount(16, 'data')->json('data');
        expect($queries)->toHaveCount(1);
    } finally {
        $active = false;
    }
    foreach ($movements as $movement) {
        expect($data[$movement->id]['compensated_minor'])->toBe(999999999999)
            ->and($data[$movement->id]['available_minor'])->toBe(1);
    }
    foreach ($list as $resource) {
        expect($resource['compensated_minor'])->toBe(999999999999)->and($resource['net_amount_minor'])->toBe(1)
            ->and($resource['compensations'][0]['amount_minor'])->toBe(999999999999);
    }
});

it('suma y resta enteros bigint por encima de la precisión de un float sin perder unidades', function () {
    // El esquema admite BIGINT: la lectura debe conservar también importes por encima del límite de alta HTTP.
    $amount = 9007199254740993;
    $expense = flowtPosted($this->owner, 'expense', $amount, [$this->wallet->id => -$amount]);
    $first = flowtPosted($this->owner, 'income', 9007199254740000, [$this->wallet->id => 9007199254740000]);
    $second = flowtPosted($this->owner, 'income', 993, [$this->wallet->id => 993]);
    foreach ([[$first, 9007199254740000], [$second, 992]] as [$income, $compensated]) {
        TransactionCompensation::query()->create([
            'user_id' => $this->owner->id, 'income_transaction_id' => $income->id,
            'expense_transaction_id' => $expense->id, 'amount_minor' => $compensated,
        ]);
    }
    $this->getJson('/api/v1/flowt/transactions/'.$expense->id)->assertOk()
        ->assertJsonPath('data.compensated_minor', 9007199254740992)->assertJsonPath('data.net_amount_minor', 1);
    $data = app(TransactionCompensations::class)->forTransactions($this->owner->id, [$expense, $first, $second]);
    expect($data[$expense->id]['compensated_minor'])->toBe(9007199254740992)
        ->and($data[$expense->id]['available_minor'])->toBe(1)->and($data[$second->id]['available_minor'])->toBe(1);
    $this->getJson('/api/v1/flowt/transactions?compensable_with='.$second->id)->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $expense->id)->assertJsonPath('data.0.net_amount_minor', 1);
});
