<?php

namespace Flowt\Transactions;

use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\Models\WalletDebtEntry;
use Platform\Realtime\Actions\NotifyChange;

class TransactionChanges
{
    public function __construct(private NotifyChange $notify) {}

    public function execute(Transaction $transaction, string $action, ?string $previousBankId = null): void
    {
        $userId = $transaction->user_id;
        $this->notify->execute($userId, 'flowt', 'transactions', $action, [$transaction->id]);
        /** @var list<string> $walletIds */
        $walletIds = $transaction->entries()->pluck('wallet_id')->all();
        foreach (WalletDebtEntry::query()->where('user_id', $userId)->where('transaction_id', $transaction->id)->get() as $debt) {
            $walletIds[] = $debt->borrower_wallet_id;
            $walletIds[] = $debt->lender_wallet_id;
        }
        if ($walletIds !== []) {
            $this->notify->execute($userId, 'flowt', 'wallets', 'updated', $walletIds);
        }
        $bankIds = array_values(array_filter([$previousBankId, $transaction->financial_account_id]));
        if ($bankIds !== []) {
            $this->notify->execute($userId, 'flowt', 'banks', 'updated', $bankIds);
        }
    }
}
