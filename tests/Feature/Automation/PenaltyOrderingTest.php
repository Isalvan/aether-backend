<?php

use Automation\Penalties\Consumers\FlowtPenaltyResultsConsumer;
use Automation\Penalties\Models\Penalty;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Flowt\Penalties\Consumers\PenaltiesConsumer;
use Flowt\Penalties\Models\PenaltyTransaction;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Accounts\Models\UserPreference;
use Platform\Events\Envelope;
use Platform\Events\Models\OutboxMessage;
use Platform\Notifications\Models\Notification;

require_once __DIR__.'/Fixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-14T12:00:00Z'));
    $this->user = UserFactory::new()->create();
    $this->rule = automationRule($this->user);
});

it('un reembolso antes del comando de cobro publica anulación sin transacción y evita el cobro tardío', function () {
    automationShortfall($this->user, 1);
    automationShortfall($this->user, 0, 1);
    $request = OutboxMessage::query()->where('event_name', 'automation.penalty.requested')->sole();
    $refund = OutboxMessage::query()->where('event_name', 'automation.penalty.refund_requested')->sole();
    $consumer = app(PenaltiesConsumer::class);
    $consumer->handle(Envelope::fromOutbox($refund));
    $consumer->handle(Envelope::fromOutbox($request));
    $consumer->handle(Envelope::fromOutbox($refund));
    automationDrain();
    $result = OutboxMessage::query()->where('event_name', 'flowt.penalty.voided')->sole();
    expect($result->payload['transaction_id'])->toBeNull()
        ->and(Penalty::query()->sole()->status)->toBe(Penalty::REFUNDED)
        ->and(Transaction::query()->count())->toBe(0)
        ->and(PenaltyTransaction::query()->sole()->status)->toBe('voided');
});

it('un reembolso de una multa rechazada termina sin transacción ni error', function () {
    automationShortfall($this->user, 1);
    // El rechazo se provoca borrando la cartera después de que Automation haya solicitado el cobro.
    Wallet::query()->findOrFail($this->rule->source_wallet_id)->delete();
    automationDrain();
    expect(Penalty::query()->sole()->status)->toBe(Penalty::REJECTED);
    automationShortfall($this->user, 0, 1);
    automationDrain();
    $result = OutboxMessage::query()->where('event_name', 'flowt.penalty.voided')->sole();
    expect($result->payload['transaction_id'])->toBeNull()
        ->and(Penalty::query()->sole()->status)->toBe(Penalty::REFUNDED)
        ->and(Transaction::query()->count())->toBe(0);
});

it('una respuesta de cobro tardía conserva la devolución solicitada y no envía un aviso de cobro', function () {
    automationShortfall($this->user, 1);
    $request = OutboxMessage::query()->where('event_name', 'automation.penalty.requested')->sole();
    app(PenaltiesConsumer::class)->handle(Envelope::fromOutbox($request));
    $posted = OutboxMessage::query()->where('event_name', 'flowt.penalty.posted')->sole();
    automationShortfall($this->user, 0, 1);
    app(FlowtPenaltyResultsConsumer::class)->handle(Envelope::fromOutbox($posted));
    app(FlowtPenaltyResultsConsumer::class)->handle(Envelope::fromOutbox($posted));
    expect(Penalty::query()->sole()->status)->toBe(Penalty::REFUND_REQUESTED)->and(Notification::query()->count())->toBe(0);
    automationDrain();
    expect(Penalty::query()->sole()->status)->toBe(Penalty::REFUNDED)
        ->and(Transaction::query()->sole()->status)->toBe('voided')
        ->and(Notification::query()->where('type', 'automation.penalty.refunded')->count())->toBe(1);
});

it('una respuesta de anulación recibida antes que la de cobro conserva el estado reembolsado', function () {
    automationShortfall($this->user, 1);
    $request = OutboxMessage::query()->where('event_name', 'automation.penalty.requested')->sole();
    app(PenaltiesConsumer::class)->handle(Envelope::fromOutbox($request));
    $posted = OutboxMessage::query()->where('event_name', 'flowt.penalty.posted')->sole();
    automationShortfall($this->user, 0, 1);
    $refund = OutboxMessage::query()->where('event_name', 'automation.penalty.refund_requested')->sole();
    app(PenaltiesConsumer::class)->handle(Envelope::fromOutbox($refund));
    $voided = OutboxMessage::query()->where('event_name', 'flowt.penalty.voided')->sole();
    $consumer = app(FlowtPenaltyResultsConsumer::class);
    $consumer->handle(Envelope::fromOutbox($voided));
    $before = Penalty::query()->sole()->fresh()->getAttributes();
    $consumer->handle(Envelope::fromOutbox($posted));
    $consumer->handle(Envelope::fromOutbox($voided));
    expect(Penalty::query()->sole()->getAttributes())->toEqual($before)
        ->and(Notification::query()->where('type', 'automation.penalty.posted')->count())->toBe(0)
        ->and(Notification::query()->where('type', 'automation.penalty.refunded')->count())->toBe(1);
});

it('la fecha de operación es el día local de la petición aunque el consumidor se retrase', function () {
    UserPreference::query()->create(['user_id' => $this->user->id, 'timezone' => 'Pacific/Auckland', 'locale' => 'es-ES', 'theme' => 'system']);
    $this->travelTo(CarbonImmutable::parse('2026-10-18T23:30:00Z'));
    automationShortfall($this->user, 1);
    $this->travelTo(CarbonImmutable::parse('2026-10-22T09:00:00Z'));
    automationDrain();
    expect(Transaction::query()->sole()->occurred_at->copy()->setTimezone('Pacific/Auckland')->format('Y-m-d H:i:s'))
        ->toBe('2026-10-19 00:00:00');
});

it('la activación utiliza el lunes de la zona del usuario aunque en UTC siga siendo domingo', function () {
    $user = UserFactory::new()->create();
    UserPreference::query()->create(['user_id' => $user->id, 'timezone' => 'Pacific/Auckland', 'locale' => 'es-ES', 'theme' => 'system']);
    $this->travelTo(CarbonImmutable::parse('2026-10-18T23:30:00Z'));
    $rule = automationRule($user);
    expect($rule->activation_week_start->toDateString())->toBe('2026-10-19');
    automationShortfall($user, 1, week: '2026-10-12');
    automationDrain();
    expect(Penalty::query()->where('user_id', $user->id)->sole()->status)->toBe(Penalty::SKIPPED);
});
