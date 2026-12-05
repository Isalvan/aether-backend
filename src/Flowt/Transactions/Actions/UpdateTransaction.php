<?php

namespace Flowt\Transactions\Actions;

use Flowt\Penalties\Models\PenaltyTransaction;
use Flowt\Reviews\ReviewFields;
use Flowt\Subscriptions\TransactionSubscription;
use Flowt\Transactions\Exceptions\InternalNotApplicable;
use Flowt\Transactions\Exceptions\TaxKindNotApplicable;
use Flowt\Transactions\Exceptions\TransactionHasPenalty;
use Flowt\Transactions\Exceptions\TransactionNotPosted;
use Flowt\Transactions\Exceptions\TransactionVoided;
use Flowt\Transactions\Http\TransactionResource;
use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\TransactionChanges;
use Flowt\Transactions\TransactionFinancialAccount;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;

class UpdateTransaction
{
    public function __construct(private ValidateTransactionCategory $category) {}

    /** @param array<string, mixed> $data */
    public function ensureFinancialChangesAllowed(string $userId, string $transactionId, array $data): void
    {
        if (array_intersect(['amount_minor', 'kind', 'entries', 'wallet_id', 'from_wallet_id', 'to_wallet_id'], array_keys($data)) === []) {
            return;
        }
        DB::transaction(function () use ($userId, $transactionId): void {
            $transaction = Transaction::query()->where('user_id', $userId)->whereKey($transactionId)->lockForUpdate()->first();
            // El bloqueo del movimiento serializa esta comprobación con su anulación o corrección.
            if ($transaction !== null && PenaltyTransaction::query()->where('user_id', $userId)->where('transaction_id', $transaction->id)->exists()) {
                throw new TransactionHasPenalty;
            }
        });
    }

    /** @param array{concept?: string, category_id?: string|null, subscription_id?: string|null, financial_account_id?: string|null, notes?: string|null, occurred_at?: string, tax_kind?: string|null, is_internal?: bool} $data */
    public function execute(string $userId, string $transactionId, array $data): ?Transaction
    {
        return DB::transaction(function () use ($userId, $transactionId, $data): ?Transaction {
            User::query()->whereKey($userId)->lock('FOR NO KEY UPDATE')->firstOrFail();
            $this->ensureFinancialChangesAllowed($userId, $transactionId, $data);
            $transaction = Transaction::query()->where('user_id', $userId)->whereKey($transactionId)->lockForUpdate()->first();
            if ($transaction === null) {
                return null;
            }
            if ($transaction->isVoided()) {
                throw new TransactionVoided;
            }
            if ($transaction->status !== Transaction::STATUS_POSTED) {
                throw new TransactionNotPosted;
            }
            $previousBankId = $transaction->financial_account_id;
            if (array_key_exists('category_id', $data)) {
                $this->category->execute($userId, $transaction->kind, $data['category_id']);
                $transaction->category_id = $data['category_id'];
            }
            if (array_key_exists('tax_kind', $data)) {
                // La marca del usuario manda sobre la propuesta de la IA; null devuelve la decisión a la propuesta.
                if ($data['tax_kind'] !== null && ! in_array($transaction->kind, [Transaction::KIND_INCOME, Transaction::KIND_EXPENSE], true)) {
                    throw new TaxKindNotApplicable;
                }
                $transaction->tax_kind = $data['tax_kind'];
            }
            if (array_key_exists('is_internal', $data)) {
                if ((bool) $data['is_internal'] && ! in_array($transaction->kind, [Transaction::KIND_INCOME, Transaction::KIND_EXPENSE], true)) {
                    throw new InternalNotApplicable;
                }
                $transaction->is_internal = (bool) $data['is_internal'];
            }
            if (array_key_exists('notes', $data)) {
                $transaction->notes = $data['notes'];
            }
            if (array_key_exists('financial_account_id', $data)) {
                $transaction->financial_account_id = TransactionFinancialAccount::validate($userId, $data['financial_account_id']);
            }
            if (array_key_exists('subscription_id', $data)) {
                $transaction->subscription_id = TransactionSubscription::validate($userId, $transaction->kind, $data['subscription_id']);
            }
            if (isset($data['concept'])) {
                $transaction->concept = $data['concept'];
            }
            if (isset($data['occurred_at'])) {
                $transaction->occurred_at = Carbon::parse($data['occurred_at'])->utc();
            }
            // Lo que edita el usuario queda protegido frente a la revisión asistida, y la versión sube para que una
            // propuesta preparada antes no pise el cambio.
            ReviewFields::markManual($transaction, array_values(array_filter(['concept', 'category_id', 'subscription_id'], fn (string $field): bool => $transaction->isDirty($field))));
            $transaction->save();

            app(TransactionChanges::class)->execute($transaction, 'updated', $previousBankId);

            return $transaction->load(TransactionResource::RELATIONS);
        });
    }
}
