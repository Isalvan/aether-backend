<?php

use Flowt\Categories\Models\Category;
use Flowt\Transactions\Actions\PostTransaction;
use Flowt\Transactions\Actions\UpdateTransaction;
use Flowt\Transactions\Actions\VoidTransaction;
use Flowt\Transactions\Exceptions\CategoryNotApplicable;
use Flowt\Transactions\Exceptions\CurrencyMismatch;
use Flowt\Transactions\Exceptions\EntriesDoNotBalance;
use Flowt\Transactions\Exceptions\TransactionNotPosted;
use Flowt\Transactions\Exceptions\TransactionVoided;
use Flowt\Transactions\Exceptions\WalletNotUsable;
use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\Models\TransactionEntry;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Platform\Audit\Models\AuditEntry;

uses(RefreshDatabase::class);

it('revierte el movimiento y el primer asiento si falla la inserción del segundo', function () {
    $user = flowtUser();
    $first = flowtWallet($user);
    $second = flowtWallet($user);
    $insertedBeforeFailure = null;
    Transaction::query();
    TransactionEntry::query();
    $dispatcher = TransactionEntry::getEventDispatcher();
    TransactionEntry::setEventDispatcher(clone $dispatcher);
    TransactionEntry::creating(function (TransactionEntry $entry) use ($second, &$insertedBeforeFailure): void {
        if ($entry->wallet_id === $second->id) {
            $insertedBeforeFailure = TransactionEntry::query()->where('transaction_id', $entry->transaction_id)->count();
            // Violación real del CHECK amount_minor <> 0 en PostgreSQL, después del primer INSERT.
            $entry->amount_minor = 0;
        }
    });
    try {
        expect(fn () => app(PostTransaction::class)->execute($user->id, [
            'kind' => 'income', 'concept' => 'Atómico', 'amount_minor' => 100,
            'entries' => [
                ['wallet_id' => $first->id, 'amount_minor' => 40],
                ['wallet_id' => $second->id, 'amount_minor' => 60],
            ],
        ]))->toThrow(QueryException::class);
    } finally {
        TransactionEntry::setEventDispatcher($dispatcher);
    }
    expect($insertedBeforeFailure)->toBe(1)->and(Transaction::query()->count())->toBe(0)
        ->and(TransactionEntry::query()->count())->toBe(0);
});

it('comprueba la suma persistida antes de confirmar aunque un observador altere el asiento', function () {
    $user = flowtUser();
    $wallet = flowtWallet($user);
    Transaction::query();
    TransactionEntry::query();
    $dispatcher = TransactionEntry::getEventDispatcher();
    TransactionEntry::setEventDispatcher(clone $dispatcher);
    TransactionEntry::creating(function (TransactionEntry $entry): void {
        $entry->amount_minor++;
    });
    try {
        expect(fn () => app(PostTransaction::class)->execute($user->id, [
            'kind' => 'income', 'concept' => 'Comprobación final', 'amount_minor' => 100,
            'entries' => [['wallet_id' => $wallet->id, 'amount_minor' => 100]],
        ]))->toThrow(EntriesDoNotBalance::class);
    } finally {
        TransactionEntry::setEventDispatcher($dispatcher);
    }
    expect(Transaction::query()->count())->toBe(0)->and(TransactionEntry::query()->count())->toBe(0);
});

it('bloquea transferencias cruzadas en el mismo orden ascendente de carteras', function () {
    $user = flowtUser();
    $a = flowtWallet($user);
    $b = flowtWallet($user);
    $queries = [];
    $active = true;
    DB::listen(function (QueryExecuted $query) use (&$queries, &$active): void {
        if ($active && str_contains($query->sql, 'flowt_wallets') && str_contains(strtolower($query->sql), 'for update')) {
            $queries[] = ['sql' => strtolower($query->sql), 'bindings' => $query->bindings];
        }
    });
    try {
        foreach ([[$a->id, $b->id], [$b->id, $a->id]] as [$from, $to]) {
            app(PostTransaction::class)->execute($user->id, [
                'kind' => 'transfer', 'concept' => 'Cruzada', 'amount_minor' => 100,
                'entries' => [['wallet_id' => $from, 'amount_minor' => -100], ['wallet_id' => $to, 'amount_minor' => 100]],
            ]);
        }
    } finally {
        $active = false;
    }
    $ordered = [$a->id, $b->id];
    sort($ordered, SORT_STRING);
    expect($queries)->toHaveCount(2)->and($queries[0]['sql'])->toContain('order by "id" asc for update')
        ->and($queries[1]['sql'])->toBe($queries[0]['sql'])
        ->and($queries[0]['bindings'])->toBe([$user->id, ...$ordered])
        ->and($queries[1]['bindings'])->toBe($queries[0]['bindings']);
});

it('permite al importador usar la misma acción sin petición HTTP', function () {
    $user = flowtUser();
    $wallet = flowtWallet($user);
    $transaction = app(PostTransaction::class)->execute($user->id, [
        'kind' => 'income', 'concept' => 'Importación', 'amount_minor' => 100,
        'occurred_at' => '2026-01-01T12:00:00+01:00',
        'entries' => [['wallet_id' => $wallet->id, 'amount_minor' => 100]],
    ], source: 'import');

    expect($transaction->source)->toBe('import')->and($transaction->status)->toBe('posted')
        ->and($transaction->entries)->toHaveCount(1)->and($transaction->occurred_at->utc()->toISOString())->toBe('2026-01-01T11:00:00.000000Z');
});

it('aplica rechazos de dominio incluso fuera del controlador', function (string $case, string $exception) {
    $user = flowtUser();
    $a = flowtWallet($user);
    $b = flowtWallet($user);
    $data = ['kind' => 'income', 'concept' => 'Acción', 'amount_minor' => 100,
        'entries' => [['wallet_id' => $a->id, 'amount_minor' => 100]]];
    switch ($case) {
        case 'sum':
            $data['entries'][0]['amount_minor'] = 99;
            break;
        case 'duplicate':
            $data['entries'] = [['wallet_id' => $a->id, 'amount_minor' => 50], ['wallet_id' => $a->id, 'amount_minor' => 50]];
            break;
        case 'archived':
            $a->update(['is_active' => false]);
            break;
        case 'foreign':
            $data['entries'][0]['wallet_id'] = flowtWallet(flowtUser())->id;
            break;
        case 'currency':
            $b->update(['currency' => 'USD']);
            $data['kind'] = 'transfer';
            $data['entries'] = [['wallet_id' => $a->id, 'amount_minor' => -100], ['wallet_id' => $b->id, 'amount_minor' => 100]];
            break;
        case 'category':
            $data['category_id'] = Category::query()->create(['user_id' => $user->id, 'label' => 'Gasto', 'kind' => 'expense'])->id;
            break;
        case 'income-sign':
            $data['entries'][0]['amount_minor'] = -100;
            break;
        case 'expense-sign':
            $data['kind'] = 'expense';
            break;
        case 'transfer-sum':
            $data['kind'] = 'transfer';
            $data['entries'] = [['wallet_id' => $a->id, 'amount_minor' => -100], ['wallet_id' => $b->id, 'amount_minor' => 99]];
            break;
    }
    expect(fn () => app(PostTransaction::class)->execute($user->id, $data))->toThrow($exception);
    expect(Transaction::query()->count())->toBe(0)->and(TransactionEntry::query()->count())->toBe(0);
})->with([
    ['sum', EntriesDoNotBalance::class], ['duplicate', EntriesDoNotBalance::class],
    ['archived', WalletNotUsable::class], ['foreign', WalletNotUsable::class],
    ['currency', CurrencyMismatch::class], ['category', CategoryNotApplicable::class],
    ['income-sign', EntriesDoNotBalance::class], ['expense-sign', EntriesDoNotBalance::class],
    ['transfer-sum', EntriesDoNotBalance::class],
]);

it('bloquea el movimiento antes de consultar su estado en edición y anulación', function () {
    $user = flowtUser();
    $wallet = flowtWallet($user);
    $transaction = flowtPosted($user, 'income', 100, [$wallet->id => 100]);
    $queries = [];
    $active = true;
    DB::listen(function (QueryExecuted $query) use (&$queries, &$active): void {
        if ($active && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'from "flowt_transactions"')) {
            $queries[] = strtolower($query->sql);
        }
    });
    try {
        app(UpdateTransaction::class)->execute($user->id, $transaction->id, ['concept' => 'Editado']);
        app(VoidTransaction::class)->execute($user, $transaction->id);
        expect(fn () => app(UpdateTransaction::class)->execute($user->id, $transaction->id, ['concept' => 'Prohibido']))
            ->toThrow(TransactionVoided::class);
    } finally {
        $active = false;
    }
    expect($queries)->toHaveCount(3);
    foreach ($queries as $sql) {
        expect($sql)->toContain('for update');
    }
    expect($transaction->fresh()->concept)->toBe('Editado')->and($transaction->fresh()->status)->toBe('voided');
});

it('revierte la anulación si no se puede insertar su auditoría', function () {
    $user = flowtUser();
    $wallet = flowtWallet($user);
    $transaction = flowtPosted($user, 'income', 100, [$wallet->id => 100]);
    AuditEntry::query();
    $dispatcher = AuditEntry::getEventDispatcher();
    AuditEntry::setEventDispatcher(clone $dispatcher);
    AuditEntry::creating(function (AuditEntry $entry): void {
        if ($entry->action === 'flowt.transaction.voided') {
            throw new RuntimeException('Fallo de auditoría de prueba.');
        }
    });
    try {
        expect(fn () => app(VoidTransaction::class)->execute($user, $transaction->id))->toThrow(RuntimeException::class);
    } finally {
        AuditEntry::setEventDispatcher($dispatcher);
    }
    expect($transaction->fresh()->status)->toBe('posted')->and($transaction->fresh()->voided_at)->toBeNull()
        ->and(AuditEntry::query()->where('action', 'flowt.transaction.voided')->count())->toBe(0);
});

it('limita la edición a movimientos contabilizados aunque la base admita pendientes', function () {
    $user = flowtUser();
    $wallet = flowtWallet($user);
    $transaction = flowtPosted($user, 'income', 100, [$wallet->id => 100], ['status' => 'pending']);
    expect(fn () => app(UpdateTransaction::class)->execute($user->id, $transaction->id, ['concept' => 'Prohibido']))
        ->toThrow(TransactionNotPosted::class);
    expect($transaction->fresh()->concept)->toBe('Movimiento de prueba');
});
