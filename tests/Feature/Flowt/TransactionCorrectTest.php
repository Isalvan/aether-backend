<?php

use Carbon\CarbonImmutable;
use Flowt\Transactions\Actions\CorrectTransaction;
use Flowt\Transactions\Models\FinancialAccount;
use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\Models\TransactionCompensation;
use Flowt\Wallets\Models\WalletDebtEntry;
use Flowt\Wallets\Models\WalletExtraApplication;
use Flowt\Wallets\WalletBalances;
use Flowt\Wallets\WalletDebts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Platform\Audit\Models\AuditEntry;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-14T12:00:00Z'));
    $this->user = flowtUser();
    $this->wallet = flowtWallet($this->user, ['wallet_type' => 'primary', 'allocation_type' => 'remainder']);
    Auth::forgetGuards();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => $this->user->session_version]);
});

afterEach(function () {
    $this->travelBack();
});

it('corrige importe cartera o tipo preservando el libro original y auditando solo identificadores', function (string $case) {
    $otherWallet = flowtWallet($this->user);
    $original = flowtPosted($this->user, 'expense', 100, [$this->wallet->id => -100]);
    $originalEntries = $original->entries()->get()->map(fn ($entry): array => $entry->fresh()->getAttributes())->all();
    $body = ['kind' => $case === 'kind' ? 'income' : 'expense', 'concept' => 'Corregido',
        'amount_minor' => $case === 'amount' ? 325 : 100, 'wallet_id' => $case === 'wallet' ? $otherWallet->id : $this->wallet->id];
    $new = $this->postJson('/api/v1/flowt/transactions/'.$original->id.'/correct', $body)->assertCreated()
        ->assertJsonPath('meta.voided_transaction_id', $original->id)->assertJsonPath('data.kind', $body['kind'])
        ->assertJsonPath('data.amount_minor', $body['amount_minor'])->json('data.id');
    expect($new)->not->toBe($original->id)->and($original->fresh()->status)->toBe('voided')
        ->and($original->fresh()->amount_minor)->toBe(100)
        ->and($original->entries()->get()->map(fn ($entry): array => $entry->fresh()->getAttributes())->all())->toEqual($originalEntries)
        ->and(app(WalletBalances::class)->forWallet($this->user->id, $this->wallet->id))->toBe(match ($case) {
            'amount' => -325, 'wallet' => 0, default => 100,
        })
        ->and(app(WalletBalances::class)->forWallet($this->user->id, $otherWallet->id))->toBe($case === 'wallet' ? -100 : 0);
    $audit = AuditEntry::query()->where('action', 'flowt.transaction.corrected')->sole();
    expect($audit->metadata)->toEqual(['original_transaction_id' => $original->id, 'new_transaction_id' => $new])
        ->and($audit->actor_user_id)->toBe($this->user->id)->and($audit->target_id)->toBe($new);
})->with(['amount', 'wallet', 'kind']);

it('aplica reparto automático o explícito al nuevo movimiento', function (bool $automatic) {
    $fixed = flowtWallet($this->user, ['allocation_type' => 'fixed', 'fixed_allocation_minor' => 200]);
    $original = flowtPosted($this->user, 'expense', 100, [$this->wallet->id => -100]);
    $bank = FinancialAccount::query()->create(['user_id' => $this->user->id, 'name' => 'Banco', 'currency' => 'EUR']);
    $body = ['kind' => 'income', 'concept' => 'Ingreso corregido', 'amount_minor' => 500, 'notes' => 'Nota sintética',
        'occurred_at' => '2026-10-01T12:00:00Z', 'financial_account_id' => $bank->id];
    if (! $automatic) {
        $body['entries'] = [['wallet_id' => $fixed->id, 'amount_minor' => 125], ['wallet_id' => $this->wallet->id, 'amount_minor' => 375]];
    }
    $id = $this->postJson('/api/v1/flowt/transactions/'.$original->id.'/correct', $body)->assertCreated()
        ->assertJsonPath('data.financial_account.id', $bank->id)->assertJsonPath('data.notes', 'Nota sintética')->json('data.id');
    expect(Transaction::query()->findOrFail($id)->entries()->pluck('amount_minor', 'wallet_id')->all())
        ->toEqual([$fixed->id => $automatic ? 200 : 125, $this->wallet->id => $automatic ? 300 : 375])
        ->and(app(WalletBalances::class)->forWallet($this->user->id, $fixed->id))->toBe($automatic ? 200 : 125)
        ->and(app(WalletBalances::class)->forWallet($this->user->id, $this->wallet->id))->toBe($automatic ? 300 : 375);
})->with([true, false]);

it('rechaza originales anulados con 409', function () {
    $original = flowtPosted($this->user, 'income', 100, [$this->wallet->id => 100]);
    $original->forceFill(['status' => 'voided', 'voided_at' => now()])->save();
    $before = $original->fresh()->getAttributes();
    $this->postJson('/api/v1/flowt/transactions/'.$original->id.'/correct', ['kind' => 'income', 'concept' => 'Nuevo', 'amount_minor' => 50])
        ->assertStatus(409);
    expect($original->fresh()->getAttributes())->toEqual($before)->and(Transaction::query()->count())->toBe(1);
});

it('rechaza originales pendientes sin contabilizar con 409', function () {
    $original = flowtPosted($this->user, 'income', 100, [$this->wallet->id => 100], ['status' => 'pending']);
    $before = $original->fresh()->getAttributes();
    $this->postJson('/api/v1/flowt/transactions/'.$original->id.'/correct', ['kind' => 'income', 'concept' => 'Nuevo', 'amount_minor' => 50])
        ->assertStatus(409);
    expect($original->fresh()->getAttributes())->toEqual($before)->and(Transaction::query()->count())->toBe(1);
});

it('exige retirar las compensaciones vigentes y permite corregir con enlaces a anulados', function (bool $active) {
    $original = flowtPosted($this->user, 'income', 100, [$this->wallet->id => 100]);
    $expense = flowtPosted($this->user, 'expense', 50, [$this->wallet->id => -50]);
    if (! $active) {
        $expense->forceFill(['status' => 'voided', 'voided_at' => now()])->save();
    }
    TransactionCompensation::query()->create(['user_id' => $this->user->id, 'income_transaction_id' => $original->id,
        'expense_transaction_id' => $expense->id, 'amount_minor' => 50]);
    $response = $this->postJson('/api/v1/flowt/transactions/'.$original->id.'/correct', ['kind' => 'income', 'concept' => 'Nuevo', 'amount_minor' => 200]);
    if ($active) {
        $response->assertStatus(409)->assertJsonPath('message', 'Quita antes las compensaciones de este movimiento.');
        expect($original->fresh()->status)->toBe('posted')->and(Transaction::query()->count())->toBe(2)
            ->and(app(WalletBalances::class)->forWallet($this->user->id, $this->wallet->id))->toBe(50);
    } else {
        $response->assertCreated();
        expect(app(WalletBalances::class)->forWallet($this->user->id, $this->wallet->id))->toBe(200);
    }
})->with([true, false]);

it('revierte anulación y auditoría si el nuevo falla después de anular el original', function (string $case) {
    $original = flowtPosted($this->user, 'income', 100, [$this->wallet->id => 100]);
    $before = $original->fresh()->getAttributes();
    $auditCount = AuditEntry::query()->count();
    $other = flowtUser();
    $foreignWallet = flowtWallet($other);
    $foreignBank = FinancialAccount::query()->create(['user_id' => $other->id, 'name' => 'Ajeno', 'currency' => 'EUR']);
    $body = ['kind' => 'income', 'concept' => 'Nuevo', 'amount_minor' => 200, 'wallet_id' => $this->wallet->id];
    if ($case === 'balance') {
        unset($body['wallet_id']);
        $body['entries'] = [['wallet_id' => $this->wallet->id, 'amount_minor' => 199]];
    } elseif ($case === 'wallet') {
        $body['wallet_id'] = $foreignWallet->id;
    } else {
        $body['financial_account_id'] = $foreignBank->id;
    }
    $this->postJson('/api/v1/flowt/transactions/'.$original->id.'/correct', $body)->assertUnprocessable();
    expect($original->fresh()->getAttributes())->toEqual($before)->and(Transaction::query()->count())->toBe(1)
        ->and(AuditEntry::query()->count())->toBe($auditCount)
        ->and(app(WalletBalances::class)->forWallet($this->user->id, $this->wallet->id))->toBe(100);
})->with(['balance', 'wallet', 'bank']);

it('deshace la devolución de deuda del original antes de aplicar el nuevo', function (bool $automatic) {
    $borrower = flowtWallet($this->user, ['allocation_type' => 'fixed', 'fixed_allocation_minor' => 800,
        'top_up_target_minor' => 500, 'top_up_source_wallet_id' => $this->wallet->id]);
    $this->postJson('/api/v1/flowt/wallets/'.$borrower->id.'/top-up')->assertCreated();
    $original = $this->postJson('/api/v1/flowt/transactions', ['kind' => 'income', 'concept' => 'Ingreso', 'amount_minor' => 1000])->assertCreated()->json('data.id');
    expect(app(WalletDebts::class)->forUser($this->user->id))->toBe([]);
    $body = ['kind' => 'income', 'concept' => 'Corregido', 'amount_minor' => $automatic ? 200 : 600];
    if (! $automatic) {
        $body['wallet_id'] = $this->wallet->id;
    }
    $new = $this->postJson('/api/v1/flowt/transactions/'.$original.'/correct', $body)->assertCreated()->json('data.id');
    expect(app(WalletDebts::class)->forUser($this->user->id)[$borrower->id]['outstanding_minor'])->toBe($automatic ? 300 : 500)
        ->and(app(WalletBalances::class)->forWallet($this->user->id, $borrower->id))->toBe(500)
        ->and(app(WalletBalances::class)->forWallet($this->user->id, $this->wallet->id))->toBe($automatic ? -300 : 100)
        ->and(WalletDebtEntry::query()->where('transaction_id', $original)->sole()->amount_minor)->toBe(-500)
        ->and(WalletDebtEntry::query()->where('transaction_id', $new)->count())->toBe($automatic ? 1 : 0);
})->with([true, false]);

it('reaplica las extras al corregir una nómina automática en el mismo mes', function () {
    $extra = flowtWallet($this->user, ['extra_allocation_minor' => 125, 'extra_allocation_months' => [10]]);
    $body = ['kind' => 'income', 'concept' => 'Nómina octubre', 'amount_minor' => 500, 'occurred_at' => '2026-10-01T12:00:00Z'];
    $original = $this->postJson('/api/v1/flowt/transactions', $body)->assertCreated()->json('data.id');
    $new = $this->postJson('/api/v1/flowt/transactions/'.$original.'/correct', [...$body, 'amount_minor' => 700])->assertCreated()->json('data.id');
    expect(WalletExtraApplication::query()->where('transaction_id', $new)->sole()->wallet_id)->toBe($extra->id)
        ->and(WalletExtraApplication::query()->count())->toBe(2)
        ->and(app(WalletBalances::class)->forWallet($this->user->id, $extra->id))->toBe(125)
        ->and(app(WalletBalances::class)->forWallet($this->user->id, $this->wallet->id))->toBe(575);
});

it('revierte el movimiento nuevo ya insertado si falla la auditoría de corrección', function () {
    $original = flowtPosted($this->user, 'income', 100, [$this->wallet->id => 100]);
    $before = $original->fresh()->getAttributes();
    AuditEntry::query();
    $auditCount = AuditEntry::query()->count();
    $dispatcher = AuditEntry::getEventDispatcher();
    AuditEntry::setEventDispatcher(clone $dispatcher);
    $inserted = false;
    AuditEntry::creating(function (AuditEntry $audit) use ($original, &$inserted): void {
        if ($audit->action === 'flowt.transaction.corrected') {
            $inserted = $original->fresh()->isVoided() && Transaction::query()->count() === 2;
            throw new RuntimeException('Fallo sintético de auditoría.');
        }
    });
    try {
        expect(fn () => app(CorrectTransaction::class)->execute($this->user, $original->id, [
            'kind' => 'income', 'concept' => 'Nuevo', 'amount_minor' => 200,
        ], null))->toThrow(RuntimeException::class);
    } finally {
        AuditEntry::setEventDispatcher($dispatcher);
    }
    expect($inserted)->toBeTrue()->and($original->fresh()->getAttributes())->toEqual($before)
        ->and(Transaction::query()->count())->toBe(1)->and(AuditEntry::query()->count())->toBe($auditCount)
        ->and(app(WalletBalances::class)->forWallet($this->user->id, $this->wallet->id))->toBe(100);
});

it('conserva el original si anularlo dejaría deuda negativa', function () {
    $borrower = flowtWallet($this->user, ['allocation_type' => 'fixed', 'fixed_allocation_minor' => 100,
        'top_up_target_minor' => 500, 'top_up_source_wallet_id' => $this->wallet->id]);
    $original = $this->postJson('/api/v1/flowt/wallets/'.$borrower->id.'/top-up')->assertCreated()->json('data.transaction.id');
    $this->postJson('/api/v1/flowt/transactions', ['kind' => 'income', 'concept' => 'Ingreso', 'amount_minor' => 200])->assertCreated();
    $model = Transaction::query()->findOrFail($original);
    $before = $model->fresh()->getAttributes();
    $balances = app(WalletBalances::class)->forUser($this->user->id);
    $this->postJson('/api/v1/flowt/transactions/'.$original.'/correct', ['kind' => 'income', 'concept' => 'Nuevo', 'amount_minor' => 100])
        ->assertStatus(409);
    expect($model->fresh()->getAttributes())->toEqual($before)->and(Transaction::query()->count())->toBe(2)
        ->and(app(WalletBalances::class)->forUser($this->user->id))->toEqual($balances)
        ->and(app(WalletDebts::class)->forUser($this->user->id)[$borrower->id]['outstanding_minor'])->toBe(400);
});
