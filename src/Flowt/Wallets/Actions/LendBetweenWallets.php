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
use Platform\Realtime\Actions\NotifyChange;

/**
 * Préstamo a plazos entre carteras, como «Es un préstamo» en el traspaso de Flowt: mueve el importe,
 * abre la deuda y fija la cuota que devolverá cada nómina (el importe entre los meses, redondeado al alza).
 */
class LendBetweenWallets
{
    public const MAX_MONTHS = 36;

    public function __construct(
        private WalletMutation $mutation, private WalletBalances $balances, private WalletDebts $debts,
        private PostTransaction $post, private RecordAuditEntry $audit,
    ) {}

    /** @return array{wallet: Wallet, transaction: Transaction} */
    public function execute(User $user, string $borrowerId, string $lenderId, int $amountMinor, int $months): array
    {
        return $this->mutation->execute($user, function (Collection $wallets) use ($user, $borrowerId, $lenderId, $amountMinor, $months): array {
            /** @var Collection<int, Wallet> $wallets */
            $wallet = $this->mutation->find($wallets, strtolower($borrowerId));
            $lender = $wallets->firstWhere('id', strtolower($lenderId));
            if ($lender === null || $lender->id === $wallet->id) {
                throw WalletException::field('lender_wallet_id', 'Elige otra cartera propia como prestamista.');
            }
            foreach ([$wallet, $lender] as $side) {
                if (! $side->is_active || $side->wallet_type === 'cash') {
                    throw WalletException::field('lender_wallet_id', 'Las dos carteras deben estar activas y no ser de metálico.');
                }
            }
            if ($lender->currency !== $wallet->currency) {
                throw WalletException::field('lender_wallet_id', 'Las dos carteras deben tener la misma divisa.');
            }
            if ($amountMinor <= 0 || $amountMinor > config('flowt.max_amount_minor')) {
                throw WalletException::field('amount_minor', 'El importe debe ser mayor que cero y no superar el máximo por movimiento.');
            }
            if ($months < 1 || $months > self::MAX_MONTHS) {
                throw WalletException::field('months', 'El plazo debe ser un número entero entre 1 y '.self::MAX_MONTHS.' meses.');
            }
            $debt = $this->debts->forUser($user->id)[$wallet->id] ?? null;
            if ($debt !== null && $debt['outstanding_minor'] > 0) {
                throw WalletException::field('wallet', $wallet->name.' ya tiene un préstamo pendiente; sáldalo antes.');
            }
            if ($this->balances->forWallet($user->id, $lender->id) < $amountMinor) {
                throw WalletException::field('amount_minor', 'Saldo insuficiente en la cartera prestamista.');
            }

            $transaction = $this->post->execute($user->id, [
                'kind' => Transaction::KIND_TRANSFER, 'concept' => 'Préstamo a '.$wallet->name, 'amount_minor' => $amountMinor,
                'entries' => [
                    ['wallet_id' => $lender->id, 'amount_minor' => -$amountMinor],
                    ['wallet_id' => $wallet->id, 'amount_minor' => $amountMinor],
                ],
            ], 'automation');
            WalletDebtEntry::query()->create([
                'user_id' => $user->id, 'borrower_wallet_id' => $wallet->id, 'lender_wallet_id' => $lender->id,
                'transaction_id' => $transaction->id, 'amount_minor' => $amountMinor,
            ]);
            $wallet->update(['debt_installment_minor' => intdiv($amountMinor + $months - 1, $months)]);
            app(NotifyChange::class)->execute($user->id, 'flowt', 'wallets', 'updated', [$wallet->id]);
            $this->audit->execute('flowt.wallet.loan_received', $user, $wallet);

            return ['wallet' => $wallet, 'transaction' => $transaction];
        });
    }
}
