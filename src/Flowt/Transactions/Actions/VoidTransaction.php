<?php

namespace Flowt\Transactions\Actions;

use Flowt\Transactions\Exceptions\ConflictingWalletDebt;
use Flowt\Transactions\Exceptions\InactiveWalletDebt;
use Flowt\Transactions\Exceptions\NegativeWalletDebt;
use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\TransactionChanges;
use Flowt\Wallets\Models\Wallet;
use Flowt\Wallets\Models\WalletDebtEntry;
use Flowt\Wallets\WalletBalances;
use Flowt\Wallets\WalletDebts;
use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;

class VoidTransaction
{
    public function __construct(private RecordAuditEntry $audit, private WalletDebts $debts) {}

    /**
     * deferDebtValidation solo para reconstrucción histórica: el consumidor debe validar
     * el libro de deudas completo antes de confirmar su transacción exterior.
     */
    public function execute(User $actor, string $transactionId, bool $deferDebtValidation = false): ?Transaction
    {
        return DB::transaction(function () use ($actor, $transactionId, $deferDebtValidation): ?Transaction {
            $transaction = Transaction::query()->where('user_id', $actor->id)->whereKey($transactionId)->lockForUpdate()->first();
            if ($transaction === null) {
                return null;
            }
            if (! $transaction->isVoided()) {
                $debtEntries = WalletDebtEntry::query()->where('user_id', $actor->id)->where('transaction_id', $transaction->id)->get();
                $ids = $transaction->entries()->pluck('wallet_id')->all();
                foreach ($debtEntries as $entry) {
                    $ids[] = $entry->borrower_wallet_id;
                    $ids[] = $entry->lender_wallet_id;
                }
                $wallets = Wallet::withTrashed()->where('user_id', $actor->id)->whereIn('id', array_unique($ids))
                    ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $debts = $debtEntries->isEmpty() || $deferDebtValidation ? [] : $this->debts->forUser($actor->id);
                foreach ($debtEntries->groupBy(fn (WalletDebtEntry $entry): string => $entry->borrower_wallet_id.':'.$entry->lender_wallet_id) as $pair) {
                    if ($deferDebtValidation) {
                        continue;
                    }
                    /** @var WalletDebtEntry $entry */
                    $entry = $pair->first();
                    $outstanding = $this->debts->forPair($actor->id, $entry->borrower_wallet_id, $entry->lender_wallet_id);
                    $removed = WalletBalances::sum($pair->pluck('amount_minor')->all());
                    $remaining = WalletBalances::sum([$outstanding, -$removed]);
                    if ($remaining < 0) {
                        throw new NegativeWalletDebt;
                    }
                    $borrower = $wallets->get($entry->borrower_wallet_id);
                    $lender = $wallets->get($entry->lender_wallet_id);
                    if ($remaining > 0 && ($borrower === null || $lender === null ||
                        ! $borrower->is_active || ! $lender->is_active || $borrower->trashed() || $lender->trashed())) {
                        throw new InactiveWalletDebt;
                    }
                    $current = $debts[$entry->borrower_wallet_id] ?? null;
                    if ($removed < 0 && $current !== null && $current['lender_wallet_id'] !== $entry->lender_wallet_id) {
                        throw new ConflictingWalletDebt;
                    }
                }
                $transaction->status = Transaction::STATUS_VOIDED;
                $transaction->voided_at = now()->utc();
                $transaction->save();
                app(TransactionChanges::class)->execute($transaction, 'voided');
                $this->audit->execute('flowt.transaction.voided', $actor, $transaction);
            }

            return $transaction->load(['entries.wallet', 'category']);
        });
    }
}
