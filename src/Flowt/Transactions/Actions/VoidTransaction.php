<?php

namespace Flowt\Transactions\Actions;

use Flowt\Transactions\Models\Transaction;
use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;

class VoidTransaction
{
    public function __construct(private RecordAuditEntry $audit) {}

    public function execute(User $actor, string $transactionId): ?Transaction
    {
        return DB::transaction(function () use ($actor, $transactionId): ?Transaction {
            $transaction = Transaction::query()->where('user_id', $actor->id)->whereKey($transactionId)->lockForUpdate()->first();
            if ($transaction === null) {
                return null;
            }
            if (! $transaction->isVoided()) {
                $transaction->status = Transaction::STATUS_VOIDED;
                $transaction->voided_at = now()->utc();
                $transaction->save();
                $this->audit->execute('flowt.transaction.voided', $actor, $transaction);
            }

            return $transaction->load(['entries.wallet', 'category']);
        });
    }
}
