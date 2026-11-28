<?php

namespace Flowt\Wallets\Actions;

use Flowt\Transactions\Actions\PostTransaction;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\Exceptions\WalletException;
use Flowt\Wallets\Models\Wallet;
use Flowt\Wallets\Models\WalletDebtEntry;
use Flowt\Wallets\WalletBalances;
use Flowt\Wallets\WalletDebts;
use Illuminate\Database\Eloquent\Collection;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;

class TopUpWallet
{
    public function __construct(
        private WalletMutation $mutation, private WalletBalances $balances, private WalletDebts $debts,
        private PostTransaction $post, private RecordAuditEntry $audit,
    ) {}

    /** @return array{wallet: Wallet, transaction: Transaction} */
    public function execute(User $user, string $id): array
    {
        return $this->mutation->execute($user, function (Collection $wallets) use ($user, $id): array {
            $wallet = $this->mutation->find($wallets, strtolower($id));
            if (! $wallet->is_active) {
                throw WalletException::field('wallet', 'La cartera debe estar activa para subsanarla.');
            }
            if ($wallet->top_up_target_minor === null) {
                throw WalletException::field('wallet', 'La cartera no tiene un mínimo configurado.');
            }
            $balance = $this->balances->forWallet($user->id, $wallet->id);
            if ($balance >= $wallet->top_up_target_minor) {
                throw WalletException::field('wallet', 'El saldo ya alcanza el mínimo configurado.');
            }
            $candidates = $wallets->filter(fn (Wallet $other): bool => $other->id !== $wallet->id &&
                $other->is_active && $other->currency === $wallet->currency)->sortBy([['sort_order', 'asc'], ['id', 'asc']]);
            $lender = $wallet->top_up_source_wallet_id !== null
                ? $candidates->firstWhere('id', $wallet->top_up_source_wallet_id)
                : ($candidates->firstWhere('allocation_type', 'remainder') ?? $candidates->firstWhere('wallet_type', 'primary') ?? $candidates->first());
            if ($lender === null) {
                throw WalletException::field('wallet', 'No hay una cartera prestamista utilizable.');
            }
            $debt = $this->debts->forUser($user->id)[$wallet->id] ?? null;
            if ($debt !== null && $debt['lender_wallet_id'] !== $lender->id) {
                throw WalletException::field('wallet', 'Hay que saldar primero la deuda con la otra cartera prestamista.');
            }
            $amount = WalletBalances::sum([$wallet->top_up_target_minor, -$balance]);
            if ($amount > config('flowt.max_amount_minor')) {
                throw WalletException::field('wallet', 'El importe necesario supera el máximo permitido por movimiento.');
            }
            $transaction = $this->post->execute($user->id, [
                'kind' => Transaction::KIND_TRANSFER, 'concept' => 'Préstamo a '.$wallet->name, 'amount_minor' => $amount,
                'entries' => [
                    ['wallet_id' => $lender->id, 'amount_minor' => -$amount],
                    ['wallet_id' => $wallet->id, 'amount_minor' => $amount],
                ],
            ], 'automation');
            WalletDebtEntry::query()->create([
                'user_id' => $user->id, 'borrower_wallet_id' => $wallet->id, 'lender_wallet_id' => $lender->id,
                'transaction_id' => $transaction->id, 'amount_minor' => $amount,
            ]);
            // Subsanar sin deuda previa abre una deuda sin plazos: la cuota de un préstamo anterior ya no aplica.
            if (($debt['outstanding_minor'] ?? 0) <= 0 && $wallet->debt_installment_minor !== null) {
                $wallet->update(['debt_installment_minor' => null]);
            }
            $this->audit->execute('flowt.wallet.topped_up', $user, $wallet);

            return ['wallet' => $wallet, 'transaction' => $transaction];
        });
    }
}
