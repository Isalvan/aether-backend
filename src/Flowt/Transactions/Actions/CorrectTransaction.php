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
            // La sustitución puede tocar otras carteras o repartir entre todas. Bloquear
            // el conjunto en orden antes de VoidTransaction evita ampliar un bloqueo
            // parcial en un orden distinto al de PostTransaction y el reparto automático.
            Wallet::withTrashed()->where('user_id', $actor->id)->orderBy('id')->lockForUpdate()->get();
            $this->void->execute($actor, $original->id);
            $replacement = $this->record->execute($actor->id, $data, $entries);
            $this->audit->execute('flowt.transaction.corrected', $actor, $replacement, [
                'original_transaction_id' => $original->id, 'new_transaction_id' => $replacement->id,
            ]);

            return $replacement;
        });
    }
}
