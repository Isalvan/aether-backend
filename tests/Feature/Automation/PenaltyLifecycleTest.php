<?php

use Automation\Penalties\Actions\UpdatePenaltyRule;
use Automation\Penalties\Consumers\FlowtPenaltyResultsConsumer;
use Automation\Penalties\Consumers\ZenithComplianceConsumer;
use Automation\Penalties\Models\Penalty;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Flowt\Penalties\Consumers\PenaltiesConsumer;
use Flowt\Penalties\Models\PenaltyTransaction;
use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\Models\TransactionEntry;
use Flowt\Wallets\Models\Wallet;
use Flowt\Wallets\WalletBalances;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Events\Envelope;
use Platform\Events\Models\OutboxMessage;
use Platform\Notifications\Models\Notification;
use Zenith\Compliance\Actions\EvaluateWeek;

require_once __DIR__.'/Fixtures.php';
require_once __DIR__.'/../Zenith/PlanFixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-14T12:00:00Z'));
    $this->user = UserFactory::new()->create();
    $this->rule = automationRule($this->user);
});

it('un déficit de cero a dos pide y contabiliza un traspaso por unidad sin comprobar saldo', function () {
    automationShortfall($this->user, 2);
    expect(Penalty::query()->where('status', Penalty::REQUESTED)->count())->toBe(2)
        ->and(OutboxMessage::query()->where('event_name', 'automation.penalty.requested')->count())->toBe(2);
    automationDrain();
    expect(Penalty::query()->where('status', Penalty::POSTED)->count())->toBe(2)
        ->and(Transaction::query()->count())->toBe(2)->and(TransactionEntry::query()->count())->toBe(4)
        ->and(PenaltyTransaction::query()->count())->toBe(2)
        ->and(Notification::query()->where('type', 'automation.penalty.posted')->count())->toBe(2);
    foreach (Penalty::query()->orderBy('unit')->get() as $penalty) {
        $transaction = Transaction::query()->findOrFail($penalty->transaction_id);
        expect($transaction->concept)->toBe('Multa ZenithFit: Entrenamiento no realizado (semana del 12/10/2026, n.º '.$penalty->unit.')')
            ->and($transaction->source)->toBe('automation')->and($transaction->kind)->toBe('transfer')
            ->and($transaction->currency)->toBe('EUR')->and($transaction->amount_minor)->toBe(1000)
            ->and($transaction->entries()->where('wallet_id', $this->rule->source_wallet_id)->sole()->amount_minor)->toBe(-1000)
            ->and($transaction->entries()->where('wallet_id', $this->rule->target_wallet_id)->sole()->amount_minor)->toBe(1000);
    }
    expect(app(WalletBalances::class)->forWallet($this->user->id, $this->rule->source_wallet_id))->toBe(-2000);
    $notification = Notification::query()->firstOrFail();
    expect($notification->body)->toContain('10,00 EUR')->toContain('12/10/2026')->and($notification->action_url)->toBeNull();
});

it('no duplica multas, comandos, traspasos ni notificaciones al repetir los sobres directamente', function () {
    $zenith = automationShortfall($this->user, 2);
    app(ZenithComplianceConsumer::class)->handle($zenith);
    // También una nueva entrega lógica con distinto id respeta la clave de negocio.
    automationShortfall($this->user, 2);
    $requests = OutboxMessage::query()->where('event_name', 'automation.penalty.requested')->get();
    foreach ($requests as $request) {
        $handler = app(PenaltiesConsumer::class);
        $handler->handle(Envelope::fromOutbox($request));
        $handler->handle(Envelope::fromOutbox($request));
        $handler->handle(automationEnvelope('automation.penalty.requested', $this->user->id, $request->payload));
    }
    automationDrain();
    foreach (OutboxMessage::query()->where('event_name', 'flowt.penalty.posted')->get() as $response) {
        app(FlowtPenaltyResultsConsumer::class)->handle(Envelope::fromOutbox($response));
    }
    expect(Penalty::query()->count())->toBe(2)->and(Transaction::query()->count())->toBe(2)
        ->and(OutboxMessage::query()->where('event_name', 'automation.penalty.requested')->count())->toBe(2)
        ->and(OutboxMessage::query()->where('event_name', 'flowt.penalty.posted')->count())->toBe(2)
        ->and(Notification::query()->count())->toBe(2);
});

it('al bajar de dos a uno y luego a cero anula primero la unidad más alta sin borrar asientos', function () {
    automationShortfall($this->user, 2);
    automationDrain();
    $one = Penalty::query()->where('unit', 1)->sole();
    $two = Penalty::query()->where('unit', 2)->sole();
    automationShortfall($this->user, 1, 2);
    expect($two->fresh()->status)->toBe(Penalty::REFUND_REQUESTED)->and($one->fresh()->status)->toBe(Penalty::POSTED);
    automationDrain();
    expect($two->fresh()->status)->toBe(Penalty::REFUNDED)
        ->and(Transaction::query()->findOrFail($two->transaction_id)->status)->toBe('voided')
        ->and(Transaction::query()->findOrFail($one->transaction_id)->status)->toBe('posted');
    $resolved = automationShortfall($this->user, 0, 1);
    automationDrain();
    app(ZenithComplianceConsumer::class)->handle($resolved);
    automationDrain();
    expect(Penalty::query()->where('status', Penalty::REFUNDED)->count())->toBe(2)
        ->and(Transaction::query()->count())->toBe(2)->and(TransactionEntry::query()->count())->toBe(4)
        ->and(Transaction::query()->where('status', 'voided')->count())->toBe(2)
        ->and(app(WalletBalances::class)->forWallet($this->user->id, $this->rule->source_wallet_id))->toBe(0)
        ->and(app(WalletBalances::class)->forWallet($this->user->id, $this->rule->target_wallet_id))->toBe(0)
        ->and(Notification::query()->where('type', 'automation.penalty.refunded')->count())->toBe(2)
        ->and(OutboxMessage::query()->where('event_name', 'automation.penalty.refund_requested')->count())->toBe(2);
});

it('un descenso de tres a cero solicita las devoluciones en orden descendente', function () {
    automationShortfall($this->user, 3);
    automationDrain();
    automationShortfall($this->user, 0, 3);
    $ids = OutboxMessage::query()->where('event_name', 'automation.penalty.refund_requested')->orderBy('id')->get()
        ->map(fn (OutboxMessage $message): int => Penalty::query()->findOrFail($message->payload['penalty_id'])->unit)->all();
    expect($ids)->toBe([3, 2, 1]);
});

it('al aumentar de uno a tres solo pide las dos unidades nuevas', function () {
    automationShortfall($this->user, 1);
    automationDrain();
    $first = Penalty::query()->sole()->fresh()->getAttributes();
    automationShortfall($this->user, 3, 1);
    automationDrain();
    expect(Penalty::query()->count())->toBe(3)->and(Transaction::query()->count())->toBe(3)
        ->and(Penalty::query()->where('unit', 1)->sole()->getAttributes())->toEqual($first);
});

it('no cobra semanas anteriores al lunes de activación pero sí la misma semana', function () {
    automationShortfall($this->user, 2, week: '2026-10-05');
    automationDrain();
    expect(Penalty::query()->where('status', Penalty::SKIPPED)->count())->toBe(2)->and(Transaction::query()->count())->toBe(0);
    automationShortfall($this->user, 1);
    automationDrain();
    expect(Transaction::query()->count())->toBe(1);
});

it('una regla desactivada registra unidades omitidas que no se cobran al activarla después', function () {
    app(UpdatePenaltyRule::class)->execute($this->user, ['enabled' => false]);
    automationShortfall($this->user, 2);
    app(UpdatePenaltyRule::class)->execute($this->user, ['enabled' => true]);
    automationShortfall($this->user, 2);
    automationDrain();
    expect(Penalty::query()->where('status', Penalty::SKIPPED)->count())->toBe(2)
        ->and(OutboxMessage::query()->where('event_name', 'automation.penalty.requested')->count())->toBe(0)
        ->and(Transaction::query()->count())->toBe(0);
    automationShortfall($this->user, 3, 2);
    automationDrain();
    expect(Penalty::query()->where('unit', 3)->sole()->status)->toBe(Penalty::POSTED)->and(Transaction::query()->count())->toBe(1);
});

it('sin regla persistida tampoco cobra y conserva las unidades omitidas', function () {
    $other = UserFactory::new()->create();
    automationShortfall($other, 1);
    automationDrain();
    expect(Penalty::query()->where('user_id', $other->id)->sole()->status)->toBe(Penalty::SKIPPED)
        ->and(Transaction::query()->count())->toBe(0);
});

it('rechaza sin contabilizar si una cartera se borra, archiva o cambia de divisa después', function (string $case) {
    automationShortfall($this->user, 1);
    $wallet = Wallet::query()->findOrFail($this->rule->source_wallet_id);
    match ($case) {
        'borrada' => $wallet->delete(),
        'inactiva' => $wallet->update(['is_active' => false]),
        'otra divisa' => $wallet->update(['currency' => 'USD']),
    };
    automationDrain();
    $penalty = Penalty::query()->sole();
    expect($penalty->status)->toBe(Penalty::REJECTED)->and($penalty->rejection_reason)->not->toBeNull()
        ->and($penalty->transaction_id)->toBeNull()->and(Transaction::query()->count())->toBe(0)
        ->and(TransactionEntry::query()->count())->toBe(0)->and(Notification::query()->count())->toBe(0)
        ->and(OutboxMessage::query()->where('event_name', 'flowt.penalty.rejected')->count())->toBe(1);
})->with(['borrada', 'inactiva', 'otra divisa']);

it('devuelve sin límite temporal aunque la regla se desactive o la cartera se elimine', function () {
    automationShortfall($this->user, 1);
    automationDrain();
    app(UpdatePenaltyRule::class)->execute($this->user, ['enabled' => false]);
    Wallet::query()->findOrFail($this->rule->target_wallet_id)->delete();
    $this->travelTo(CarbonImmutable::parse('2031-01-01T12:00:00Z'));
    automationShortfall($this->user, 0, 1);
    automationDrain();
    expect(Penalty::query()->sole()->status)->toBe(Penalty::REFUNDED)
        ->and(Transaction::query()->sole()->status)->toBe('voided');
});

it('conserva importe y carteras de la petición aunque la regla cambie antes de contabilizar', function () {
    automationShortfall($this->user, 1);
    $wallets = automationWallets($this->user);
    app(UpdatePenaltyRule::class)->execute($this->user, ['amount_minor' => 12345, ...$wallets]);
    automationDrain();
    $transaction = Transaction::query()->sole();
    expect($transaction->amount_minor)->toBe(1000)
        ->and($transaction->entries()->where('wallet_id', $this->rule->source_wallet_id)->sole()->amount_minor)->toBe(-1000);
    automationShortfall($this->user, 2, 1);
    automationDrain();
    expect(Penalty::query()->where('unit', 2)->sole()->amount_minor)->toBe(12345);
});

it('usa el importe y la divisa configurados también en el libro y en la notificación', function () {
    $source = flowtWallet($this->user, ['currency' => 'USD']);
    $target = flowtWallet($this->user, ['currency' => 'USD']);
    app(UpdatePenaltyRule::class)->execute($this->user, ['amount_minor' => 100000, 'currency' => 'USD',
        'source_wallet_id' => $source->id, 'target_wallet_id' => $target->id]);
    automationShortfall($this->user, 1);
    automationDrain();
    expect(Transaction::query()->sole()->amount_minor)->toBe(100000)
        ->and(Transaction::query()->sole()->currency)->toBe('USD')
        ->and(Notification::query()->sole()->body)->toContain('1000,00 USD');
});

it('rechaza si ambas carteras cambian a una divisa distinta de la solicitada', function () {
    automationShortfall($this->user, 1);
    Wallet::query()->whereIn('id', [$this->rule->source_wallet_id, $this->rule->target_wallet_id])->update(['currency' => 'USD']);
    automationDrain();
    expect(Penalty::query()->sole()->status)->toBe(Penalty::REJECTED)->and(Transaction::query()->count())->toBe(0);
});

it('no vuelve a cobrar una unidad que ya fue reembolsada', function () {
    automationShortfall($this->user, 1);
    automationDrain();
    automationShortfall($this->user, 0, 1);
    automationDrain();
    automationShortfall($this->user, 1);
    automationDrain();
    expect(Penalty::query()->sole()->status)->toBe(Penalty::REFUNDED)->and(Transaction::query()->count())->toBe(1);
});

it('la resolución recibida antes de la declaración impide cobrar unidades ya recuperadas', function () {
    automationShortfall($this->user, 0, 2);
    automationShortfall($this->user, 2, 0);
    automationDrain();
    expect(Penalty::query()->where('status', Penalty::SKIPPED)->count())->toBe(2)->and(Transaction::query()->count())->toBe(0);
});

it('usa el concepto del worker antiguo con el día del plan incumplido', function () {
    app(ZenithComplianceConsumer::class)->handle(automationEnvelope('zenith.compliance.shortfall_declared', $this->user->id, [
        'week_start' => '2026-10-12', 'shortfall' => 2, 'previous_shortfall' => 0, 'missed_dates' => ['2026-10-13', '2026-10-15'],
    ]));
    automationDrain();
    expect(Transaction::query()->orderBy('concept')->pluck('concept')->all())->toBe([
        'Multa ZenithFit: Entrenamiento no realizado (2026-10-13)', 'Multa ZenithFit: Entrenamiento no realizado (2026-10-15)',
    ]);
});

it('conserva la fecha de cada multa ya cobrada y asigna fechas distintas al crecer el déficit en la misma semana', function () {
    // Plan de 4 días: lunes 12, martes 13, miércoles 14 y domingo 18 de octubre de 2026.
    fixtureTrainingPlan($this->user, [4]);
    $evaluate = app(EvaluateWeek::class);
    $consumer = app(ZenithComplianceConsumer::class);
    $processed = [];

    foreach (['2026-10-16 23:59:59', '2026-10-17 23:59:59', '2026-10-18 23:59:59', '2026-10-19 23:59:59'] as $instant) {
        $this->travelTo(CarbonImmutable::parse($instant, 'Europe/Madrid'));
        $evaluate->execute($this->user->id, '2026-10-12');
        $events = OutboxMessage::query()->where('event_name', 'zenith.compliance.shortfall_declared')
            ->whereNotIn('id', $processed)->orderBy('id')->get();
        foreach ($events as $event) {
            $processed[] = $event->id;
            $consumer->handle(Envelope::fromOutbox($event));
        }
        automationDrain();
    }

    $penalties = Penalty::query()->orderBy('unit')->get();
    expect($penalties)->toHaveCount(4)
        ->and($penalties->map(fn (Penalty $penalty): ?string => $penalty->missed_date?->toDateString())->all())
        ->toBe(['2026-10-14', '2026-10-13', '2026-10-12', '2026-10-18'])
        ->and($penalties->map(fn (Penalty $penalty): string => Transaction::query()->findOrFail($penalty->transaction_id)->concept)->all())
        ->toBe([
            'Multa ZenithFit: Entrenamiento no realizado (2026-10-14)',
            'Multa ZenithFit: Entrenamiento no realizado (2026-10-13)',
            'Multa ZenithFit: Entrenamiento no realizado (2026-10-12)',
            'Multa ZenithFit: Entrenamiento no realizado (2026-10-18)',
        ])
        ->and(app(WalletBalances::class)->forWallet($this->user->id, $this->rule->source_wallet_id))->toBe(-4000);
});
