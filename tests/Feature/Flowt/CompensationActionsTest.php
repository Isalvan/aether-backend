<?php

use Flowt\Transactions\Actions\CompensateTransaction;
use Flowt\Transactions\Actions\RemoveCompensation;
use Flowt\Transactions\Exceptions\CompensationRejected;
use Flowt\Transactions\Models\TransactionCompensation;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Platform\Audit\Models\AuditEntry;

uses(RefreshDatabase::class);

it('bloquea los movimientos en orden ascendente antes de leer disponibles desde ambos lados y al quitar', function () {
    $user = flowtUser();
    $wallet = flowtWallet($user);
    $expense = flowtPosted($user, 'expense', 1000, [$wallet->id => -1000]);
    $income = flowtPosted($user, 'income', 1000, [$wallet->id => 1000]);
    $queries = [];
    $active = true;
    DB::listen(function (QueryExecuted $query) use (&$queries, &$active): void {
        if ($active && str_starts_with(strtolower($query->sql), 'select')) {
            $queries[] = ['sql' => strtolower($query->sql), 'bindings' => $query->bindings];
        }
    });
    try {
        app(CompensateTransaction::class)->execute($user, $expense->id, [['transaction_id' => $income->id, 'amount_minor' => 100]]);
        app(CompensateTransaction::class)->execute($user, $income->id, [['transaction_id' => $expense->id, 'amount_minor' => 100]]);
        app(RemoveCompensation::class)->execute($user, $income->id, $expense->id);
    } finally {
        $active = false;
    }
    $locks = array_values(array_filter($queries, fn (array $query): bool => str_contains($query['sql'], 'for update')));
    $ids = [$expense->id, $income->id];
    sort($ids, SORT_STRING);
    expect($locks)->toHaveCount(3);
    foreach ($locks as $lock) {
        expect($lock['sql'])->toContain('from "flowt_transactions"', 'order by "id" asc for update')
            ->and($lock['bindings'])->toBe([$user->id, ...$ids]);
    }
    $locked = false;
    $reads = 0;
    foreach ($queries as $query) {
        if (str_contains($query['sql'], 'for update')) {
            $locked = true;
        }
        if (str_contains($query['sql'], 'from "flowt_transaction_compensations" as "c"')) {
            expect($locked)->toBeTrue();
            $reads++;
            $locked = false;
        }
    }
    expect($reads)->toBe(2)->and(TransactionCompensation::query()->count())->toBe(0);
});

it('revierte todos los enlaces y los incrementos si falla su auditoría', function () {
    $user = flowtUser();
    $wallet = flowtWallet($user);
    $expense = flowtPosted($user, 'expense', 1000, [$wallet->id => -1000]);
    $income = flowtPosted($user, 'income', 500, [$wallet->id => 500]);
    $second = flowtPosted($user, 'income', 500, [$wallet->id => 500]);
    $link = TransactionCompensation::query()->create([
        'user_id' => $user->id, 'income_transaction_id' => $income->id,
        'expense_transaction_id' => $expense->id, 'amount_minor' => 100,
    ]);
    $before = $link->fresh()->getAttributes();
    $written = null;
    AuditEntry::query();
    $dispatcher = AuditEntry::getEventDispatcher();
    AuditEntry::setEventDispatcher(clone $dispatcher);
    AuditEntry::creating(function (AuditEntry $entry) use (&$written): void {
        if ($entry->action === 'flowt.transaction.compensated') {
            $written = TransactionCompensation::query()->count();
            throw new RuntimeException('Fallo de auditoría de prueba.');
        }
    });
    try {
        expect(fn () => app(CompensateTransaction::class)->execute($user, $expense->id, [
            ['transaction_id' => $income->id, 'amount_minor' => 200], ['transaction_id' => $second->id, 'amount_minor' => 200],
        ]))->toThrow(RuntimeException::class);
    } finally {
        AuditEntry::setEventDispatcher($dispatcher);
    }
    expect($written)->toBe(2)->and(TransactionCompensation::query()->count())->toBe(1)
        ->and($link->fresh()->getAttributes())->toEqual($before)->and(AuditEntry::query()->count())->toBe(0);
});

it('revierte la eliminación si falla su auditoría', function () {
    $user = flowtUser();
    $wallet = flowtWallet($user);
    $expense = flowtPosted($user, 'expense', 1000, [$wallet->id => -1000]);
    $income = flowtPosted($user, 'income', 500, [$wallet->id => 500]);
    $link = TransactionCompensation::query()->create([
        'user_id' => $user->id, 'income_transaction_id' => $income->id,
        'expense_transaction_id' => $expense->id, 'amount_minor' => 100,
    ]);
    $before = $link->fresh()->getAttributes();
    AuditEntry::query();
    $dispatcher = AuditEntry::getEventDispatcher();
    AuditEntry::setEventDispatcher(clone $dispatcher);
    AuditEntry::creating(function (AuditEntry $entry): void {
        if ($entry->action === 'flowt.transaction.compensation_removed') {
            throw new RuntimeException('Fallo de auditoría de prueba.');
        }
    });
    try {
        expect(fn () => app(RemoveCompensation::class)->execute($user, $expense->id, $income->id))->toThrow(RuntimeException::class);
    } finally {
        AuditEntry::setEventDispatcher($dispatcher);
    }
    expect($link->fresh()->getAttributes())->toEqual($before)->and(AuditEntry::query()->count())->toBe(0);
});

it('aplica las reglas de dominio sin depender de la validación HTTP', function (string $case) {
    $user = flowtUser();
    $wallet = flowtWallet($user);
    $expense = flowtPosted($user, 'expense', 100, [$wallet->id => -100]);
    $income = flowtPosted($user, 'income', 100, [$wallet->id => 100]);
    $allocations = [['transaction_id' => $income->id, 'amount_minor' => 100]];
    switch ($case) {
        case 'duplicate':
            $allocations[] = ['transaction_id' => strtoupper($income->id), 'amount_minor' => 1];
            break;
        case 'self':
            $allocations[0]['transaction_id'] = $expense->id;
            break;
        case 'zero':
            $allocations[0]['amount_minor'] = 0;
            break;
        case 'decimal':
            $allocations[0]['amount_minor'] = 1.5;
            break;
        case 'other-available':
            $allocations[0]['amount_minor'] = 101;
            break;
        case 'base-total':
            $second = flowtPosted($user, 'income', 100, [$wallet->id => 100]);
            $allocations[0]['amount_minor'] = 60;
            $allocations[] = ['transaction_id' => $second->id, 'amount_minor' => 41];
            break;
        case 'empty':
            $allocations = [];
            break;
    }
    expect(fn () => app(CompensateTransaction::class)->execute($user, $expense->id, $allocations))->toThrow(CompensationRejected::class);
    expect(TransactionCompensation::query()->count())->toBe(0)->and(AuditEntry::query()->count())->toBe(0);
})->with(['duplicate', 'self', 'zero', 'decimal', 'other-available', 'base-total', 'empty']);
