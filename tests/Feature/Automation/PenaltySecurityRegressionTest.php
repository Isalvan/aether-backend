<?php

use Automation\Penalties\Models\Penalty;
use Carbon\CarbonImmutable;
use Flowt\Penalties\Actions\RefundPenalty;
use Flowt\Penalties\Models\PenaltyTransaction;
use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\Models\TransactionEntry;
use Flowt\Wallets\WalletBalances;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Platform\Audit\Models\AuditEntry;
use Platform\Events\Models\OutboxMessage;

require_once __DIR__.'/Fixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-14T12:00:00Z'));
    $this->user = flowtUser();
    $this->rule = automationRule($this->user);
});

afterEach(function () {
    $this->travelBack();
});

it('resuelve y reembolsa una multa cobrada aunque la cuenta se elimine antes de la resolución', function () {
    automationShortfall($this->user, 1);
    automationDrain();
    $penalty = Penalty::query()->sole();
    $this->user->delete();

    automationShortfall($this->user, 0, 1);
    expect($penalty->fresh()->status)->toBe(Penalty::REFUND_REQUESTED);
    automationDrain();

    expect($penalty->fresh()->status)->toBe(Penalty::REFUNDED)
        ->and(Transaction::query()->sole()->status)->toBe(Transaction::STATUS_VOIDED)
        ->and(PenaltyTransaction::query()->sole()->status)->toBe('voided')
        ->and(OutboxMessage::query()->where('event_name', 'flowt.penalty.voided')->sole()->payload['transaction_id'])->toBe($penalty->transaction_id)
        ->and(app(WalletBalances::class)->forWallet($this->user->id, $this->rule->source_wallet_id))->toBe(0)
        ->and(app(WalletBalances::class)->forWallet($this->user->id, $this->rule->target_wallet_id))->toBe(0);
});

it('procesa un reembolso pendiente cuando la cuenta se elimina antes de consumirlo', function () {
    automationShortfall($this->user, 1);
    automationDrain();
    automationShortfall($this->user, 0, 1);
    $this->user->delete();
    automationDrain();

    expect(Penalty::query()->sole()->status)->toBe(Penalty::REFUNDED)
        ->and(Transaction::query()->sole()->status)->toBe(Transaction::STATUS_VOIDED)
        ->and(OutboxMessage::query()->where('event_name', 'flowt.penalty.voided')->count())->toBe(1);
});

it('responde con rechazo explícito al cobro pendiente de una cuenta eliminada sin contabilizar', function () {
    automationShortfall($this->user, 1);
    $this->user->delete();
    automationDrain();

    $result = OutboxMessage::query()->where('event_name', 'flowt.penalty.rejected')->sole();
    expect(Penalty::query()->sole()->status)->toBe(Penalty::REJECTED)
        ->and(Penalty::query()->sole()->rejection_reason)->toBe('La cuenta está eliminada.')
        ->and(PenaltyTransaction::query()->sole()->status)->toBe('rejected')
        ->and($result->payload['reason'])->toBe('La cuenta está eliminada.')
        ->and(Transaction::query()->count())->toBe(0)
        ->and(TransactionEntry::query()->count())->toBe(0);
});

it('conserva la comprobación de propietario al reembolsar con cuentas eliminadas', function () {
    automationShortfall($this->user, 1);
    automationDrain();
    $penalty = Penalty::query()->sole();
    $other = flowtUser();
    $this->user->delete();
    $other->delete();

    expect(fn () => app(RefundPenalty::class)->execute($other->id, $penalty->id))->toThrow(InvalidArgumentException::class)
        ->and(Transaction::query()->sole()->status)->toBe(Transaction::STATUS_POSTED)
        ->and(PenaltyTransaction::query()->sole()->status)->toBe('posted')
        ->and(OutboxMessage::query()->where('event_name', 'flowt.penalty.voided')->count())->toBe(0);
});

it('las declaraciones uno a dos y cero a uno desordenadas conservan los dos cobros', function () {
    automationShortfall($this->user, 2, 1);
    automationDrain();
    automationShortfall($this->user, 1, 0);
    automationDrain();

    expect(Penalty::query()->where('status', Penalty::POSTED)->count())->toBe(2)
        ->and(Transaction::query()->where('status', Transaction::STATUS_POSTED)->count())->toBe(2)
        ->and(OutboxMessage::query()->where('event_name', 'automation.penalty.refund_requested')->count())->toBe(0)
        ->and(OutboxMessage::query()->where('event_name', 'flowt.penalty.voided')->count())->toBe(0);
});

it('una declaración antigua tras resolver dos a cero no vuelve a cobrar ni pide más devoluciones', function () {
    automationShortfall($this->user, 2);
    automationDrain();
    automationShortfall($this->user, 0, 2);
    automationDrain();
    $before = Penalty::query()->orderBy('unit')->get()->map(fn (Penalty $penalty): array => $penalty->getAttributes())->all();
    automationShortfall($this->user, 2, 1);
    automationDrain();

    expect(Penalty::query()->orderBy('unit')->get()->map(fn (Penalty $penalty): array => $penalty->getAttributes())->all())->toEqual($before)
        ->and(Penalty::query()->where('status', Penalty::REFUNDED)->count())->toBe(2)
        ->and(Transaction::query()->count())->toBe(2)
        ->and(Transaction::query()->where('status', Transaction::STATUS_VOIDED)->count())->toBe(2)
        ->and(OutboxMessage::query()->where('event_name', 'automation.penalty.requested')->count())->toBe(2)
        ->and(OutboxMessage::query()->where('event_name', 'automation.penalty.refund_requested')->count())->toBe(2);
});

it('un descenso antiguo solo devuelve las unidades comprendidas en su intervalo', function () {
    automationShortfall($this->user, 3);
    automationDrain();
    automationShortfall($this->user, 0, 1);
    automationDrain();

    expect(Penalty::query()->where('unit', 1)->sole()->status)->toBe(Penalty::REFUNDED)
        ->and(Penalty::query()->where('status', Penalty::POSTED)->count())->toBe(2)
        ->and(Transaction::query()->where('status', Transaction::STATUS_VOIDED)->count())->toBe(1)
        ->and(OutboxMessage::query()->where('event_name', 'automation.penalty.refund_requested')->count())->toBe(1);
});

it('rechaza corregir el importe, tipo o carteras de una multa con 409 sin cambios', function (string $case) {
    automationShortfall($this->user, 1);
    automationDrain();
    $transaction = Transaction::query()->sole();
    $before = $transaction->getAttributes();
    $entries = TransactionEntry::query()->orderBy('id')->get()->toArray();
    $link = PenaltyTransaction::query()->sole()->getAttributes();
    $auditCount = AuditEntry::query()->count();
    $body = ['kind' => 'transfer', 'concept' => 'Corrección de multa', 'amount_minor' => 1000,
        'from_wallet_id' => $this->rule->source_wallet_id, 'to_wallet_id' => $this->rule->target_wallet_id];
    if ($case === 'importe') {
        $body['amount_minor'] = 2000;
    } elseif ($case === 'tipo') {
        $body = ['kind' => 'expense', 'concept' => 'Corrección de multa', 'amount_minor' => 1000, 'wallet_id' => $this->rule->source_wallet_id];
    } else {
        $body['to_wallet_id'] = flowtWallet($this->user)->id;
    }
    Auth::forgetGuards();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => $this->user->session_version]);
    $this->postJson('/api/v1/flowt/transactions/'.$transaction->id.'/correct', $body)->assertConflict()
        ->assertJsonPath('message', 'No se puede corregir ni modificar el importe, el tipo o las carteras de una multa automática.');

    expect($transaction->fresh()->getAttributes())->toEqual($before)
        ->and(Transaction::query()->count())->toBe(1)
        ->and(TransactionEntry::query()->orderBy('id')->get()->toArray())->toEqual($entries)
        ->and(PenaltyTransaction::query()->sole()->getAttributes())->toEqual($link)
        ->and(AuditEntry::query()->count())->toBe($auditCount)
        ->and(app(WalletBalances::class)->forWallet($this->user->id, $this->rule->source_wallet_id))->toBe(-1000);
})->with(['importe', 'tipo', 'carteras']);

it('rechaza editar la contabilidad de una multa con 409 incluso al enviar null', function (string $field, bool $null) {
    automationShortfall($this->user, 1);
    automationDrain();
    $transaction = Transaction::query()->sole();
    $before = $transaction->getAttributes();
    $entries = TransactionEntry::query()->orderBy('id')->get()->toArray();
    $value = match ($field) {
        'amount_minor' => 2000, 'kind' => 'expense', 'entries' => [], default => $this->rule->target_wallet_id,
    };
    Auth::forgetGuards();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => $this->user->session_version]);
    $this->patchJson('/api/v1/flowt/transactions/'.$transaction->id, [$field => $null ? null : $value])->assertConflict()
        ->assertJsonPath('message', 'No se puede corregir ni modificar el importe, el tipo o las carteras de una multa automática.');

    expect($transaction->fresh()->getAttributes())->toEqual($before)
        ->and(TransactionEntry::query()->orderBy('id')->get()->toArray())->toEqual($entries)
        ->and(PenaltyTransaction::query()->sole()->transaction_id)->toBe($transaction->id)
        ->and(app(WalletBalances::class)->forWallet($this->user->id, $this->rule->source_wallet_id))->toBe(-1000);
})->with(['amount_minor', 'kind', 'entries', 'wallet_id', 'from_wallet_id', 'to_wallet_id'])->with([false, true]);

it('permite editar las notas de una multa sin cambiar su contabilidad', function () {
    automationShortfall($this->user, 1);
    automationDrain();
    $transaction = Transaction::query()->sole();
    Auth::forgetGuards();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => $this->user->session_version]);
    $this->patchJson('/api/v1/flowt/transactions/'.$transaction->id, ['notes' => 'Multa revisada'])->assertOk();

    expect($transaction->fresh()->notes)->toBe('Multa revisada')
        ->and($transaction->fresh()->amount_minor)->toBe(1000)
        ->and(PenaltyTransaction::query()->sole()->transaction_id)->toBe($transaction->id);
});

it('reconoce la anulación manual al resolver la multa y termina reembolsada sin volver a anular', function () {
    automationShortfall($this->user, 1);
    automationDrain();
    $transaction = Transaction::query()->sole();
    Auth::forgetGuards();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => $this->user->session_version]);
    $this->postJson('/api/v1/flowt/transactions/'.$transaction->id.'/void')->assertOk();
    $voidedAt = $transaction->fresh()->voided_at->toISOString();
    $this->travel(1)->minutes();
    automationShortfall($this->user, 0, 1);
    automationDrain();

    expect(Penalty::query()->sole()->status)->toBe(Penalty::REFUNDED)
        ->and(PenaltyTransaction::query()->sole()->status)->toBe('voided')
        ->and($transaction->fresh()->voided_at->toISOString())->toBe($voidedAt)
        ->and(OutboxMessage::query()->where('event_name', 'flowt.penalty.voided')->sole()->payload['transaction_id'])->toBe($transaction->id)
        ->and(AuditEntry::query()->where('action', 'flowt.transaction.voided')->count())->toBe(1)
        ->and(TransactionEntry::query()->count())->toBe(2)
        ->and(app(WalletBalances::class)->forWallet($this->user->id, $this->rule->source_wallet_id))->toBe(0)
        ->and(app(WalletBalances::class)->forWallet($this->user->id, $this->rule->target_wallet_id))->toBe(0);
});
