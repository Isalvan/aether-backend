<?php

namespace Flowt\Transactions\Actions;

use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\Models\TransactionCompensation;
use Flowt\Transactions\TransactionChanges;
use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;

class RemoveCompensation
{
    public function __construct(private RecordAuditEntry $audit) {}

    public function execute(User $actor, string $transactionId, string $otherId): ?Transaction
    {
        return DB::transaction(function () use ($actor, $transactionId, $otherId): ?Transaction {
            User::query()->whereKey($actor->id)->lock('FOR NO KEY UPDATE')->firstOrFail();
            $transactionId = strtolower($transactionId);
            $otherId = strtolower($otherId);
            $ids = [$transactionId, $otherId];
            sort($ids, SORT_STRING);
            $transactions = Transaction::query()->where('user_id', $actor->id)->whereIn('id', $ids)
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $base = $transactions->get($transactionId);
            if ($base === null || ! $transactions->has($otherId)) {
                return null;
            }
            $incomeId = $base->kind === Transaction::KIND_INCOME ? $transactionId : $otherId;
            $expenseId = $base->kind === Transaction::KIND_EXPENSE ? $transactionId : $otherId;
            $link = TransactionCompensation::query()->where('user_id', $actor->id)
                ->where('income_transaction_id', $incomeId)->where('expense_transaction_id', $expenseId)->first();
            if ($link === null) {
                return null;
            }
            $link->delete();
            $this->audit->execute('flowt.transaction.compensation_removed', $actor, $base);

            foreach ($transactions as $changed) {
                app(TransactionChanges::class)->execute($changed, 'updated');
            }

            return $base->load(['entries.wallet', 'category']);
        });
    }
}
