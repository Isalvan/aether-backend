<?php

use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\Actions\TopUpWallet;
use Flowt\Wallets\Models\WalletDebtEntry;
use Flowt\Wallets\WalletBalances;
use Flowt\Wallets\WalletDebts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Platform\Audit\Models\AuditEntry;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = flowtUser();
    Auth::forgetGuards();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => $this->user->session_version]);
});

it('subsana exactamente el mínimo y elige la prestamista según cada preferencia', function (string $preference) {
    $first = flowtWallet($this->user, ['name' => 'Primera', 'sort_order' => 0]);
    $configured = flowtWallet($this->user, ['name' => 'Configurada', 'sort_order' => 3]);
    $primary = $preference === 'first' ? null : flowtWallet($this->user, ['name' => 'Principal', 'wallet_type' => 'primary', 'sort_order' => 2]);
    $remainder = in_array($preference, ['configured', 'remainder'], true)
        ? flowtWallet($this->user, ['name' => 'Resto', 'allocation_type' => 'remainder', 'sort_order' => 1]) : null;
    $lender = match ($preference) {
        'configured' => $configured, 'remainder' => $remainder, 'primary' => $primary, 'first' => $first,
    };
    $borrower = flowtWallet($this->user, ['name' => 'Deudora', 'top_up_target_minor' => 125,
        'top_up_source_wallet_id' => $preference === 'configured' ? $configured->id : null]);
    flowtPosted($this->user, 'income', 1000, [$lender->id => 1000]);
    flowtPosted($this->user, 'expense', 33, [$borrower->id => -33]);
    $locks = [];
    DB::listen(function ($query) use (&$locks) {
        if (str_contains($query->sql, 'flowt_wallets') && str_contains($query->sql, 'for update')) {
            $locks[] = $query->sql;
        }
    });

    $result = $this->postJson('/api/v1/flowt/wallets/'.$borrower->id.'/top-up')->assertCreated()
        ->assertJsonPath('data.wallet.balance_minor', 125)
        ->assertJsonPath('data.wallet.debt', ['lender_wallet_id' => $lender->id, 'lender_wallet_name' => $lender->name, 'outstanding_minor' => 158])
        ->assertJsonPath('data.transaction.kind', 'transfer')->assertJsonPath('data.transaction.source', 'automation')
        ->assertJsonPath('data.transaction.amount_minor', 158)->assertJsonPath('data.transaction.concept', 'Préstamo a Deudora');
    $movement = Transaction::query()->findOrFail($result->json('data.transaction.id'));
    expect($movement->entries()->pluck('amount_minor', 'wallet_id')->all())->toEqual([$lender->id => -158, $borrower->id => 158])
        ->and(app(WalletBalances::class)->forWallet($this->user->id, $lender->id))->toBe(842)
        ->and(WalletDebtEntry::query()->where('transaction_id', $movement->id)->sole()->amount_minor)->toBe(158);
    $audit = AuditEntry::query()->where('action', 'flowt.wallet.topped_up')->sole();
    expect($audit->target_id)->toBe($borrower->id)->and($audit->metadata)->toBe([])->and($locks)->not->toBeEmpty();
    foreach ($locks as $query) {
        expect($query)->toContain('order by "id" asc');
    }
    $this->getJson('/api/v1/flowt/wallets/'.$borrower->id)->assertOk()->assertJsonPath('data.debt.outstanding_minor', 158);
})->with(['configured', 'remainder', 'primary', 'first']);

it('acumula préstamos de la misma prestamista y rechaza otra sin cambios parciales', function () {
    $lender = flowtWallet($this->user);
    $other = flowtWallet($this->user);
    $borrower = flowtWallet($this->user, ['top_up_target_minor' => 500, 'top_up_source_wallet_id' => $lender->id]);
    $url = '/api/v1/flowt/wallets/'.$borrower->id;
    $this->postJson($url.'/top-up')->assertCreated();
    flowtPosted($this->user, 'expense', 120, [$borrower->id => -120]);
    $this->postJson($url.'/top-up')->assertCreated()->assertJsonPath('data.wallet.debt.outstanding_minor', 620);
    $this->patchJson($url, ['top_up_source_wallet_id' => $other->id])->assertOk();
    flowtPosted($this->user, 'expense', 10, [$borrower->id => -10]);
    $balances = app(WalletBalances::class)->forUser($this->user->id);
    $count = Transaction::query()->count();
    $auditCount = AuditEntry::query()->count();
    $this->postJson($url.'/top-up')->assertUnprocessable()->assertJsonValidationErrors('wallet')
        ->assertJsonPath('message', 'Hay que saldar primero la deuda con la otra cartera prestamista.');
    expect(app(WalletBalances::class)->forUser($this->user->id))->toEqual($balances)
        ->and(Transaction::query()->count())->toBe($count)->and(AuditEntry::query()->count())->toBe($auditCount)
        ->and(app(WalletDebts::class)->forUser($this->user->id)[$borrower->id]['outstanding_minor'])->toBe(620);
});

it('rechaza subsanar sin mínimo, con saldo suficiente o sin prestamista utilizable', function (string $case) {
    $lender = $case === 'no_lender' ? null : flowtWallet($this->user, ['is_active' => $case !== 'archived_source']);
    $borrower = flowtWallet($this->user, ['top_up_target_minor' => $case === 'no_target' ? null : 125,
        'top_up_source_wallet_id' => $lender?->id, 'is_active' => $case !== 'archived_borrower']);
    if ($case === 'enough') {
        flowtPosted($this->user, 'income', 125, [$borrower->id => 125]);
    }
    if ($case === 'deleted_source') {
        $lender->delete();
    }
    $count = Transaction::query()->count();
    $this->postJson('/api/v1/flowt/wallets/'.$borrower->id.'/top-up')->assertUnprocessable()->assertJsonValidationErrors('wallet');
    expect(Transaction::query()->count())->toBe($count)->and(WalletDebtEntry::query()->count())->toBe(0);
})->with(['no_target', 'enough', 'no_lender', 'archived_source', 'deleted_source', 'archived_borrower']);

it('subsana un saldo negativo incluso con un mínimo de cero', function () {
    flowtWallet($this->user);
    $borrower = flowtWallet($this->user, ['top_up_target_minor' => 0]);
    flowtPosted($this->user, 'expense', 42, [$borrower->id => -42]);
    $this->postJson('/api/v1/flowt/wallets/'.$borrower->id.'/top-up')->assertCreated()
        ->assertJsonPath('data.wallet.balance_minor', 0)->assertJsonPath('data.wallet.debt.outstanding_minor', 42);
});

it('revierte el préstamo completo si falla su auditoría', function () {
    $lender = flowtWallet($this->user);
    $borrower = flowtWallet($this->user, ['top_up_target_minor' => 125, 'top_up_source_wallet_id' => $lender->id]);
    AuditEntry::query();
    $dispatcher = AuditEntry::getEventDispatcher();
    AuditEntry::setEventDispatcher(clone $dispatcher);
    AuditEntry::creating(function (AuditEntry $entry): void {
        if ($entry->action === 'flowt.wallet.topped_up') {
            throw new RuntimeException('Fallo de auditoría de prueba.');
        }
    });
    try {
        expect(fn () => app(TopUpWallet::class)->execute($this->user, $borrower->id))->toThrow(RuntimeException::class);
    } finally {
        AuditEntry::setEventDispatcher($dispatcher);
    }
    expect(Transaction::query()->count())->toBe(0)->and(WalletDebtEntry::query()->count())->toBe(0)
        ->and(app(WalletBalances::class)->forUser($this->user->id))->toBe([])
        ->and(AuditEntry::query()->where('action', 'flowt.wallet.topped_up')->count())->toBe(0);
});
