<?php

use Automation\Penalties\Actions\UpdatePenaltyRule;
use Automation\Penalties\Consumers\FlowtPenaltyResultsConsumer;
use Automation\Penalties\Consumers\ZenithComplianceConsumer;
use Automation\Penalties\Models\PenaltyRule;
use Carbon\CarbonImmutable;
use Flowt\Penalties\Consumers\PenaltiesConsumer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Events\Envelope;
use Platform\Events\Models\ConsumedMessage;
use Platform\Events\Models\OutboxMessage;
use Platform\Identity\Models\User;

/** @return array{source_wallet_id: string, target_wallet_id: string} */
function automationWallets(User $user): array
{
    return ['source_wallet_id' => flowtWallet($user, ['name' => 'Origen'])->id,
        'target_wallet_id' => flowtWallet($user, ['name' => 'Destino'])->id];
}

/** @param array<string, mixed> $changes */
function automationRule(User $user, array $changes = []): PenaltyRule
{
    return app(UpdatePenaltyRule::class)->execute($user, ['enabled' => true, ...automationWallets($user), ...$changes]);
}

/** @param array<string, mixed> $payload */
function automationEnvelope(string $name, string $userId, array $payload, ?CarbonImmutable $occurredAt = null): Envelope
{
    return new Envelope(
        id: (string) Str::uuid7(), name: $name, version: 1, producer: explode('.', $name)[0],
        occurredAt: $occurredAt ?? CarbonImmutable::now('UTC'), correlationId: (string) Str::uuid7(),
        aggregateType: 'test.penalty', aggregateId: $payload['penalty_id'] ?? (string) Str::uuid7(),
        userId: $userId, payload: ['user_id' => $userId, ...$payload],
    );
}

function automationShortfall(User $user, int $shortfall, int $previous = 0, string $week = '2026-10-12'): Envelope
{
    $envelope = automationEnvelope(
        $shortfall < $previous ? 'zenith.compliance.shortfall_resolved' : 'zenith.compliance.shortfall_declared',
        $user->id, ['week_start' => $week, 'shortfall' => $shortfall, 'previous_shortfall' => $previous,
            'goal' => 3, 'effective_target' => 3, 'training_days' => 3 - $shortfall],
    );
    app(ZenithComplianceConsumer::class)->handle($envelope);

    return $envelope;
}

/** Encadena los handlers con sobres reales y la transacción de consumo, sin depender del broker. */
function automationDrain(): void
{
    $handlers = [
        'automation.penalty.requested' => ['flowt.penalties', PenaltiesConsumer::class],
        'automation.penalty.refund_requested' => ['flowt.penalties', PenaltiesConsumer::class],
        'flowt.penalty.posted' => ['automation.penalty_results', FlowtPenaltyResultsConsumer::class],
        'flowt.penalty.voided' => ['automation.penalty_results', FlowtPenaltyResultsConsumer::class],
        'flowt.penalty.rejected' => ['automation.penalty_results', FlowtPenaltyResultsConsumer::class],
    ];
    while (($message = OutboxMessage::query()->whereIn('event_name', array_keys($handlers))
        ->whereNotIn('id', ConsumedMessage::query()->select('message_id'))->orderBy('id')->first()) !== null) {
        [$consumer, $handler] = $handlers[$message->event_name];
        DB::transaction(function () use ($message, $consumer, $handler): void {
            ConsumedMessage::query()->create(['message_id' => $message->id, 'consumer' => $consumer, 'processed_at' => now()->utc()]);
            app($handler)->handle(Envelope::fromOutbox($message));
        });
    }
}
