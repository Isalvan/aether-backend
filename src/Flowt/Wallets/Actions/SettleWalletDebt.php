<?php

namespace Flowt\Wallets\Actions;

use Flowt\Transactions\Actions\PostTransaction;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\Exceptions\WalletException;
use Flowt\Wallets\Models\Wallet;
use Flowt\Wallets\Models\WalletDebtEntry;
use Flowt\Wallets\WalletDebts;
use Illuminate\Database\Eloquent\Collection;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;

class SettleWalletDebt
{
    public function __construct(
        private WalletMutation $mutation, private WalletDebts $debts,
        private PostTransaction $post, private RecordAuditEntry $audit,
    ) {}

    /** @return array{wallet: Wallet, transaction: Transaction} */
    public function execute(User $user, string $id): array
    {
        return $this->mutation->execute($user, function (Collection $wallets) use ($user, $id): array {
            $wallet = $this->mutation->find($wallets, strtolower($id));
            $debt = $this->debts->forUser($user->id)[$wallet->id] ?? null;
            if ($debt === null || $debt['outstanding_minor'] <= 0) {
                throw WalletException::field('wallet', 'La cartera no tiene deuda pendiente.');
            }
            $lender = $wallets->firstWhere('id', $debt['lender_wallet_id']);
            if (! $wallet->is_active || $lender === null || ! $lender->is_active || $lender->currency !== $wallet->currency) {
                throw WalletException::field('wallet', 'Las carteras de la deuda deben estar activas y tener la misma divisa.');
            }
            $amount = $debt['outstanding_minor'];
            if ($amount > config('flowt.max_amount_minor')) {
                throw WalletException::field('wallet', 'La deuda supera el máximo permitido por movimiento.');
            }
            $transaction = $this->post->execute($user->id, [
                'kind' => Transaction::KIND_TRANSFER, 'concept' => 'Devolución a '.$lender->name, 'amount_minor' => $amount,
                'entries' => [
                    ['wallet_id' => $wallet->id, 'amount_minor' => -$amount],
                    ['wallet_id' => $lender->id, 'amount_minor' => $amount],
                ],
            ], 'automation');
            WalletDebtEntry::query()->create([
                'user_id' => $user->id, 'borrower_wallet_id' => $wallet->id, 'lender_wallet_id' => $lender->id,
                'transaction_id' => $transaction->id, 'amount_minor' => -$amount,
            ]);
            if ($wallet->debt_installment_minor !== null) {
                $wallet->update(['debt_installment_minor' => null]);
            }
            $this->audit->execute('flowt.wallet.debt_settled', $user, $wallet);

            return ['wallet' => $wallet, 'transaction' => $transaction];
        });
    }
}
