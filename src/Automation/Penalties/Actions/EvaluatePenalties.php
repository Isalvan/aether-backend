<?php

namespace Automation\Penalties\Actions;

use Automation\Penalties\Models\Penalty;
use Automation\Penalties\Models\PenaltyRule;
use Illuminate\Support\Facades\DB;
use Platform\Events\Actions\RecordOutboxMessage;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;

class EvaluatePenalties
{
    public function __construct(private RecordOutboxMessage $outbox, private NotifyChange $notify) {}

    /** @param list<string> $missedDates  días del plan multados, uno por unidad (el primero es la unidad 1) */
    public function execute(string $userId, string $weekStart, int $shortfall, int $previousShortfall, array $missedDates = []): void
    {
        DB::transaction(function () use ($userId, $weekStart, $shortfall, $previousShortfall, $missedDates): void {
            $user = User::withTrashed()->whereKey($userId)->lockForUpdate()->first();
            if ($user === null || ($user->trashed() && $shortfall >= $previousShortfall)) {
                return;
            }
            $rule = PenaltyRule::forUser($userId);
            $eligible = ! $user->trashed() && $rule->enabled && $rule->activation_week_start !== null
                && $weekStart >= $rule->activation_week_start->toDateString();

            for ($unit = 1; $unit <= max($shortfall, $previousShortfall); $unit++) {
                if (Penalty::query()->where('user_id', $userId)->where('week_start', $weekStart)->where('unit', $unit)->exists()) {
                    // Una unidad omitida, rechazada o reembolsada no vuelve a cobrarse.
                    continue;
                }
                // Si la resolución llega antes que la declaración, estas unidades ya recuperadas
                // se conservan como omitidas para impedir que el mensaje antiguo las cobre después.
                $requested = $eligible && $unit <= $shortfall;
                $penalty = Penalty::query()->create([
                    'user_id' => $userId, 'week_start' => $weekStart, 'unit' => $unit,
                    'amount_minor' => $rule->amount_minor, 'currency' => $rule->currency,
                    'source_wallet_id' => $rule->source_wallet_id, 'target_wallet_id' => $rule->target_wallet_id,
                    'status' => $requested ? Penalty::REQUESTED : Penalty::SKIPPED,
                    'requested_at' => $requested ? now()->utc() : null,
                ]);
                if ($requested) {
                    $this->outbox->execute(
                        eventName: 'automation.penalty.requested', eventVersion: 1, producer: 'automation',
                        aggregateType: 'automation.penalty', aggregateId: $penalty->id,
                        payload: ['penalty_id' => $penalty->id, 'user_id' => $userId, 'week_start' => $weekStart,
                            'unit' => $unit, 'amount_minor' => $penalty->amount_minor, 'currency' => $penalty->currency,
                            'source_wallet_id' => $penalty->source_wallet_id, 'target_wallet_id' => $penalty->target_wallet_id,
                            'missed_date' => $missedDates[$unit - 1] ?? null],
                        userId: $userId,
                    );
                }
                $this->notify->execute($userId, 'automation', 'penalties', 'created', [$penalty->id]);
            }

            if ($shortfall >= $previousShortfall) {
                return;
            }
            // Solo devuelve las unidades resueltas por este descenso, de mayor a menor.
            $surplus = Penalty::query()->where('user_id', $userId)->where('week_start', $weekStart)
                ->where('unit', '>', $shortfall)->where('unit', '<=', $previousShortfall)
                ->whereIn('status', [Penalty::REQUESTED, Penalty::POSTED, Penalty::REJECTED])
                ->orderByDesc('unit')->lockForUpdate()->get();
            foreach ($surplus as $penalty) {
                $penalty->update(['status' => Penalty::REFUND_REQUESTED, 'refund_requested_at' => now()->utc()]);
                $this->outbox->execute(
                    eventName: 'automation.penalty.refund_requested', eventVersion: 1, producer: 'automation',
                    aggregateType: 'automation.penalty', aggregateId: $penalty->id,
                    payload: ['penalty_id' => $penalty->id, 'user_id' => $userId], userId: $userId,
                );
                $this->notify->execute($userId, 'automation', 'penalties', 'updated', [$penalty->id]);
            }
        });
    }
}
