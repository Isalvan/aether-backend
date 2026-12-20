<?php

namespace Flowt\Transactions\Actions;

use Flowt\Penalties\Models\PenaltyTransaction;
use Flowt\Transactions\Exceptions\CorrectionHasCompensations;
use Flowt\Transactions\Exceptions\TransactionHasPenalty;
use Flowt\Transactions\Exceptions\TransactionNotPosted;
use Flowt\Transactions\Exceptions\TransactionVoided;
use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\TransactionCompensations;
use Flowt\Wallets\Models\Wallet;
use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;

class CorrectTransaction
{
    public function __construct(private VoidTransaction $void, private RecordTransaction $record, private TransactionCompensations $compensations, private RecordAuditEntry $audit) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  list<array{wallet_id: string, amount_minor: int, wallet_field: string}>|null  $entries
     */
    public function execute(User $actor, string $transactionId, array $data, ?array $entries): ?Transaction
    {
        return DB::transaction(function () use ($actor, $transactionId, $data, $entries): ?Transaction {
            User::query()->whereKey($actor->id)->lock('FOR NO KEY UPDATE')->firstOrFail();
            // La sustitución puede tocar otras carteras o repartir entre todas.
            Wallet::withTrashed()->where('user_id', $actor->id)->orderBy('id')->lockForUpdate()->get();
            $original = Transaction::query()->where('user_id', $actor->id)->whereKey($transactionId)->lockForUpdate()->first();
            if ($original === null) {
                return null;
            }
            if ($original->isVoided()) {
                throw new TransactionVoided;
            }
            if ($original->status !== Transaction::STATUS_POSTED) {
                throw new TransactionNotPosted;
            }
            if (PenaltyTransaction::query()->where('user_id', $actor->id)->where('transaction_id', $original->id)->exists()) {
                throw new TransactionHasPenalty;
            }
            $compensations = $this->compensations->forTransactions($actor->id, [$original]);
            if ($compensations[$original->id]['compensations'] !== []) {
                throw new CorrectionHasCompensations;
            }
            $this->void->execute($actor, $original->id);
            $replacement = $this->record->execute($actor->id, $data, $entries);
            $this->audit->execute('flowt.transaction.corrected', $actor, $replacement, [
                'original_transaction_id' => $original->id, 'new_transaction_id' => $replacement->id,
            ]);

            return $replacement;
        });
    }
}
