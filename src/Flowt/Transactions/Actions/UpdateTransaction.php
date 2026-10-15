<?php

namespace Flowt\Transactions\Actions;

use Flowt\Subscriptions\TransactionSubscription;
use Flowt\Transactions\Exceptions\TransactionNotPosted;
use Flowt\Transactions\Exceptions\TransactionVoided;
use Flowt\Transactions\Models\Transaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class UpdateTransaction
{
    public function __construct(private ValidateTransactionCategory $category) {}

    /** @param array{concept?: string, category_id?: string|null, subscription_id?: string|null, notes?: string|null, occurred_at?: string} $data */
    public function execute(string $userId, string $transactionId, array $data): ?Transaction
    {
        return DB::transaction(function () use ($userId, $transactionId, $data): ?Transaction {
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
            if (array_key_exists('category_id', $data)) {
                $this->category->execute($userId, $transaction->kind, $data['category_id']);
                $transaction->category_id = $data['category_id'];
            }
            if (array_key_exists('notes', $data)) {
                $transaction->notes = $data['notes'];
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
            $transaction->save();

            return $transaction->load(['entries.wallet', 'category', 'subscription']);
        });
    }
}
