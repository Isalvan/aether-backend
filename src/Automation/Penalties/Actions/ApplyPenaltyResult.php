<?php

namespace Automation\Penalties\Actions;

use Automation\Penalties\Models\Penalty;
use Illuminate\Support\Facades\DB;
use Platform\Notifications\Actions\SendNotification;
use Platform\Notifications\Exceptions\NotificationRecipientNotFound;
use Platform\Realtime\Actions\NotifyChange;

class ApplyPenaltyResult
{
    public function __construct(private SendNotification $notifications, private NotifyChange $notify) {}

    public function execute(string $userId, string $penaltyId, string $event, ?string $transactionId, ?string $reason): void
    {
        DB::transaction(function () use ($userId, $penaltyId, $event, $transactionId, $reason): void {
            $penalty = Penalty::query()->where('user_id', $userId)->whereKey($penaltyId)->lockForUpdate()->first();
            if ($penalty === null || in_array($penalty->status, [Penalty::SKIPPED, Penalty::REFUNDED], true)) {
                return;
            }
            $notification = null;
            if ($event === 'flowt.penalty.posted') {
                if (! in_array($penalty->status, [Penalty::REQUESTED, Penalty::REFUND_REQUESTED], true)) {
                    return;
                }
                if ($penalty->posted_at !== null) {
                    return;
                }
                $penalty->transaction_id = $transactionId;
                $penalty->posted_at = now()->utc();
                // Una respuesta de cobro tardía nunca cancela una devolución ya solicitada.
                if ($penalty->status === Penalty::REQUESTED) {
                    $penalty->status = Penalty::POSTED;
                    $notification = 'posted';
                }
            } elseif ($event === 'flowt.penalty.voided') {
                if ($penalty->status !== Penalty::REFUND_REQUESTED) {
                    return;
                }
                $penalty->transaction_id = $transactionId ?? $penalty->transaction_id;
                $penalty->status = Penalty::REFUNDED;
                $penalty->refunded_at = now()->utc();
                $notification = 'refunded';
            } elseif ($event === 'flowt.penalty.rejected') {
                if (! in_array($penalty->status, [Penalty::REQUESTED, Penalty::REFUND_REQUESTED], true)) {
                    return;
                }
                $penalty->rejection_reason = $reason;
                if ($penalty->status === Penalty::REQUESTED) {
                    $penalty->status = Penalty::REJECTED;
                }
            }
            $penalty->save();
            $this->notify->execute($userId, 'automation', 'penalties', 'updated', [$penalty->id]);
            if ($notification !== null) {
                $this->sendNotification($penalty, $notification);
            }
        });
    }

    private function sendNotification(Penalty $penalty, string $result): void
    {
        // Formato monetario exacto: no convertir a coma flotante ni siquiera al presentar el importe.
        $amount = intdiv($penalty->amount_minor, 100).','.str_pad((string) ($penalty->amount_minor % 100), 2, '0', STR_PAD_LEFT).' '.$penalty->currency;
        $week = $penalty->week_start->format('d/m/Y');
        $refunded = $result === 'refunded';
        try {
            $this->notifications->execute(
                $penalty->user_id, 'automation.penalty.'.$result,
                $refunded ? 'Multa de Zenith reembolsada' : 'Multa de Zenith aplicada',
                ($refunded ? 'Se ha reembolsado' : 'Se ha aplicado').' una multa de '.$amount.' por un entrenamiento de la semana del '.$week.' (n.º '.$penalty->unit.').',
                context: ['penalty_id' => $penalty->id, 'week_start' => $penalty->week_start->toDateString(), 'amount_minor' => $penalty->amount_minor, 'currency' => $penalty->currency],
            );
        } catch (NotificationRecipientNotFound) {
            // La eliminación del destinatario no debe impedir cerrar el estado financiero.
        }
    }
}
