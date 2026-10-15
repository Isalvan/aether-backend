<?php

use Automation\Penalties\Consumers\ZenithComplianceConsumer;
use Automation\Penalties\Models\Penalty;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Flowt\Penalties\Consumers\PenaltiesConsumer;
use Flowt\Penalties\Models\PenaltyTransaction;
use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\Models\TransactionEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Platform\Events\Actions\RecordOutboxMessage;
use Platform\Events\Envelope;
use Platform\Events\Models\ConsumedMessage;
use Platform\Events\Models\OutboxMessage;

require_once __DIR__.'/Fixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-14T12:00:00Z'));
    $this->user = UserFactory::new()->create();
    automationRule($this->user);
});

it('revierte las multas y la marca de consumo si falla su registro en el outbox', function () {
    $outbox = Mockery::mock(RecordOutboxMessage::class);
    $outbox->shouldReceive('execute')->once()->andThrow(new RuntimeException('Fallo de persistencia de prueba.'));
    $this->app->instance(RecordOutboxMessage::class, $outbox);
    $envelope = automationEnvelope('zenith.compliance.shortfall_declared', $this->user->id,
        ['week_start' => '2026-10-12', 'shortfall' => 2, 'previous_shortfall' => 0]);
    expect(fn () => DB::transaction(function () use ($envelope): void {
        ConsumedMessage::query()->create(['message_id' => $envelope->id, 'consumer' => 'automation.compliance', 'processed_at' => now()->utc()]);
        app(ZenithComplianceConsumer::class)->handle($envelope);
    }))->toThrow(RuntimeException::class);
    expect(Penalty::query()->count())->toBe(0)->and(ConsumedMessage::query()->count())->toBe(0)->and(OutboxMessage::query()->count())->toBe(0);
});

it('revierte libro, asientos, enlace y marca de consumo si falla la respuesta de Flowt', function () {
    automationShortfall($this->user, 1);
    $request = OutboxMessage::query()->where('event_name', 'automation.penalty.requested')->sole();
    $outbox = Mockery::mock(RecordOutboxMessage::class);
    $outbox->shouldReceive('execute')->once()->andThrow(new RuntimeException('Fallo de persistencia de prueba.'));
    $this->app->instance(RecordOutboxMessage::class, $outbox);
    expect(fn () => DB::transaction(function () use ($request): void {
        ConsumedMessage::query()->create(['message_id' => $request->id, 'consumer' => 'flowt.penalties', 'processed_at' => now()->utc()]);
        app(PenaltiesConsumer::class)->handle(Envelope::fromOutbox($request));
    }))->toThrow(RuntimeException::class);
    expect(Transaction::query()->count())->toBe(0)->and(TransactionEntry::query()->count())->toBe(0)
        ->and(PenaltyTransaction::query()->count())->toBe(0)->and(ConsumedMessage::query()->count())->toBe(0)
        ->and(OutboxMessage::query()->count())->toBe(1)->and(Penalty::query()->sole()->status)->toBe(Penalty::REQUESTED);
});
