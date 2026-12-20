<?php

namespace Flowt\Penalties\Actions;

use Flowt\Penalties\Models\PenaltyTransaction;
use Flowt\Penalties\PenaltyEvents;
use Flowt\Transactions\Actions\VoidTransaction;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Platform\Identity\Models\User;

class RefundPenalty
{
    public function __construct(private VoidTransaction $void, private PenaltyEvents $events) {}

    public function execute(string $userId, string $penaltyId): void
    {
        DB::transaction(function () use ($userId, $penaltyId): void {
            $user = User::withTrashed()->whereKey($userId)->lock('FOR NO KEY UPDATE')->first();
            if ($user === null) {
                throw new InvalidArgumentException('La cuenta indicada no existe.');
            }
            $penalty = PenaltyTransaction::query()->where('penalty_id', $penaltyId)->lockForUpdate()->first();
            if ($penalty !== null && $penalty->user_id !== $userId) {
                throw new InvalidArgumentException('La penalización no pertenece a la cuenta indicada.');
            }
            if ($penalty?->status === 'voided') {
                return;
            }
            if ($penalty === null) {
                // Conserva la cancelación aunque el comando de cobro todavía no haya llegado.
                $penalty = new PenaltyTransaction(['penalty_id' => $penaltyId, 'user_id' => $userId]);
            }
            if ($penalty->transaction_id !== null) {
                $this->void->execute($user, $penalty->transaction_id);
            }
            $penalty->status = 'voided';
            $penalty->save();
            $this->events->publish($penalty);
        });
    }
}
