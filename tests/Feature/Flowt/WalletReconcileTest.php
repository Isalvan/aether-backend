<?php

use Carbon\CarbonImmutable;
use Flowt\Transactions\Actions\PostTransaction;
use Flowt\Transactions\Exceptions\EntriesDoNotBalance;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\WalletBalances;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Platform\Audit\Models\AuditEntry;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = flowtUser();
    Auth::forgetGuards();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => $this->user->session_version]);
});

it('contabiliza un ajuste exacto de un solo asiento positivo o negativo y permite anularlo', function (int $delta) {
    $wallet = flowtWallet($this->user, ['currency' => 'GBP']);
    flowtPosted($this->user, 'income', 1000, [$wallet->id => 1000], ['currency' => 'GBP']);
    $this->travelTo(CarbonImmutable::parse('2026-10-14T12:00:00.654321Z'));
    try {
        $id = $this->postJson('/api/v1/flowt/wallets/'.$wallet->id.'/reconcile', [
            'delta_minor' => $delta, 'user_id' => '00000000-0000-7000-8000-000000000001',
            'source' => 'migration', 'concept' => 'Ignorado', 'occurred_at' => '2000-01-01T00:00:00Z',
        ])->assertCreated()->assertJsonPath('data.kind', 'adjustment')->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.concept', 'Ajuste para cuadrar con el banco')->assertJsonPath('data.source', 'manual')
            ->assertJsonPath('data.amount_minor', abs($delta))->assertJsonPath('data.currency', 'GBP')
            ->assertJsonPath('data.occurred_at', '2026-10-14T12:00:00.000000Z')->assertJsonCount(1, 'data.entries')
            ->assertJsonPath('data.entries.0.wallet_id', $wallet->id)->assertJsonPath('data.entries.0.amount_minor', $delta)->json('data.id');
        expect(app(WalletBalances::class)->forWallet($this->user->id, $wallet->id))->toBe(1000 + $delta)
            ->and(Transaction::query()->findOrFail($id)->user_id)->toBe($this->user->id);
        $audit = AuditEntry::query()->where('action', 'flowt.wallet.reconciled')->sole();
        expect($audit->metadata)->toEqual(['transaction_id' => $id]);
        $this->postJson('/api/v1/flowt/transactions/'.$id.'/void')->assertOk();
        expect(app(WalletBalances::class)->forWallet($this->user->id, $wallet->id))->toBe(1000)
            ->and(Transaction::query()->findOrFail($id)->entries()->sole()->amount_minor)->toBe($delta);
    } finally {
        $this->travelBack();
    }
})->with([125, -1500, 1_000_000_000_000, -1_000_000_000_000]);

it('rechaza carteras de efectivo inactivas y eliminadas sin crear asientos', function (string $case) {
    $wallet = flowtWallet($this->user, ['wallet_type' => $case === 'cash' ? 'cash' : 'standard', 'is_active' => $case !== 'inactive']);
    if ($case === 'deleted') {
        $wallet->delete();
    }
    $response = $this->postJson('/api/v1/flowt/wallets/'.$wallet->id.'/reconcile', ['delta_minor' => 100]);
    $case === 'deleted' ? $response->assertNotFound() : $response->assertUnprocessable()->assertJsonValidationErrors('wallet_id');
    expect(Transaction::query()->count())->toBe(0)->and(app(WalletBalances::class)->forWallet($this->user->id, $wallet->id))->toBe(0);
})->with(['cash', 'inactive', 'deleted']);

it('valida ajustes enteros no nulos y dentro del máximo configurado', function (mixed $value) {
    $wallet = flowtWallet($this->user);
    $this->postJson('/api/v1/flowt/wallets/'.$wallet->id.'/reconcile', ['delta_minor' => $value])
        ->assertUnprocessable()->assertJsonValidationErrors('delta_minor');
    expect(Transaction::query()->count())->toBe(0)->and(app(WalletBalances::class)->forWallet($this->user->id, $wallet->id))->toBe(0);
})->with([[0], [null], [true], ['100'], [1.5], [1_000_000_000_001], [-1_000_000_000_001]]);

it('mantiene cerrado el alta general a ajustes y acota la opción de contabilización', function (string $case) {
    $wallet = flowtWallet($this->user);
    $other = flowtWallet($this->user);
    $data = ['kind' => 'adjustment', 'concept' => 'Prueba', 'amount_minor' => 100,
        'entries' => [['wallet_id' => $wallet->id, 'amount_minor' => 100]]];
    if ($case === 'many') {
        $data['entries'] = [['wallet_id' => $wallet->id, 'amount_minor' => 50], ['wallet_id' => $other->id, 'amount_minor' => 50]];
    } elseif ($case === 'mismatch') {
        $data['entries'][0]['amount_minor'] = -99;
    }
    expect(fn () => app(PostTransaction::class)->execute($this->user->id, $data,
        $case === 'source' ? 'import' : 'manual', walletReconciliation: $case !== 'disabled'))->toThrow(EntriesDoNotBalance::class);
    $this->postJson('/api/v1/flowt/transactions', ['kind' => 'adjustment', 'concept' => 'Prueba', 'amount_minor' => 100, 'wallet_id' => $wallet->id])
        ->assertUnprocessable()->assertJsonValidationErrors('kind');
    expect(Transaction::query()->count())->toBe(0);
})->with(['disabled', 'many', 'mismatch', 'source']);
