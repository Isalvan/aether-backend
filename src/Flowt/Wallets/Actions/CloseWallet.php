<?php

namespace Flowt\Wallets\Actions;

use Flowt\Transactions\Actions\AllocateAutomatically;
use Flowt\Transactions\Actions\PostTransaction;
use Flowt\Transactions\Exceptions\TransactionRejected;
use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\TransactionChanges;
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
 * «Eliminar cartera» de Flowt en una sola operación: reparte el saldo (automático o a mano) o, si la cartera debe dinero,
 * pasa la deuda a otra; después la archiva si tiene movimientos o la elimina si no.
 *
 * - auto: reparto simple entre las demás activas (fijas, porcentajes y resto, sin topes ni devoluciones).
 * - manual: el saldo exacto, repartido como indica el usuario.
 * - debt: el saldo va a la cartera elegida y la deuda con la prestamista pasa a ella (hereda la cuota si no tenía deuda).
 *   Si la elegida es la prestamista, el saldo debe cubrir toda la deuda para cancelarla.
 */
class CloseWallet
{
    public const MODES = ['auto', 'manual', 'debt'];

    public function __construct(
        private WalletMutation $mutation, private WalletBalances $balances, private WalletDebts $debts,
        private AllocateAutomatically $allocate, private PostTransaction $post, private RecordAuditEntry $audit,
    ) {}

    /**
     * @param  list<array{wallet_id: string, amount_minor: int}>  $allocations
     * @return array{wallet: Wallet, transaction: Transaction|null, archived: bool}
     */
    public function execute(User $user, string $id, string $mode, array $allocations = [], ?string $assigneeId = null): array
    {
        return $this->mutation->execute($user, function (Collection $wallets) use ($user, $id, $mode, $allocations, $assigneeId): array {
            /** @var Collection<int, Wallet> $wallets */
            $wallet = $this->mutation->find($wallets, strtolower($id));
            if ($wallet->wallet_type === 'subscriptions') {
                throw WalletException::field('wallet', 'Esta cartera la gestionan tus suscripciones.');
            }
            $balance = $this->balances->forWallet($user->id, $wallet->id);
            if ($balance < 0) {
                throw WalletException::field('wallet', 'Cubre el descubierto de la cartera antes de cerrarla.');
            }
            $others = $wallets->filter(fn (Wallet $other): bool => $other->id !== $wallet->id && $other->is_active);
            if ($wallet->is_active && $others->isEmpty()) {
                throw WalletException::field('wallet', 'No puedes eliminar tu única cartera. Crea otra primero.');
            }
            $debts = $this->debts->forUser($user->id);
            foreach ($debts as $debt) {
                if ($debt['lender_wallet_id'] === $wallet->id) {
                    throw new WalletException('Otras carteras deben dinero a esta; salda esas deudas antes de eliminarla.', 409);
                }
            }
            $debt = $debts[$wallet->id] ?? null;
            if ($debt !== null && $mode !== 'debt') {
                throw WalletException::field('mode', 'La cartera debe dinero: elige a qué cartera pasa la deuda.');
            }
            $transaction = null;
            if ($mode === 'debt') {
                if ($debt === null) {
                    throw WalletException::field('mode', 'La cartera no tiene deuda que traspasar.');
                }
                $transaction = $this->moveDebt($user, $wallet, $others, $debt, $balance, $assigneeId);
            } elseif ($balance > 0) {
                $shares = $mode === 'auto' ? $this->autoShares($user, $wallet, $balance) : $this->manualShares($wallet, $others, $balance, $allocations);
                $transaction = $this->transfer($user, $wallet, $shares);
            }

            $archived = $this->balances->hasHistory($wallet->id);
            if ($archived) {
                // Si se reactiva la cartera y se anula el cierre, su deuda conserva la cuota.
                $wallet->update(['is_active' => false]);
                $this->audit->execute('flowt.wallet.archived', $user, $wallet);
                app(NotifyChange::class)->execute($user->id, 'flowt', 'wallets', 'updated', [$wallet->id]);
            } else {
                app(NotifyChange::class)->execute($user->id, 'flowt', 'wallets', 'deleted', [$wallet->id]);
                $wallet->delete();
                $this->audit->execute('flowt.wallet.deleted', $user, $wallet);
            }
            $this->mutation->normalizeOrder($wallets->reject(fn (Wallet $other): bool => $other->id === $wallet->id));

            return ['wallet' => $wallet, 'transaction' => $transaction, 'archived' => $archived];
        });
    }

    /** @return array<string, int> */
    private function autoShares(User $user, Wallet $wallet, int $balance): array
    {
        try {
            return $this->allocate->plain($user->id, $balance, $wallet->id, $wallet->currency);
        } catch (TransactionRejected $exception) {
            throw WalletException::field('mode', $exception->getMessage());
        }
    }

    /**
     * @param  Collection<int, Wallet>  $others
     * @param  list<array{wallet_id: string, amount_minor: int}>  $allocations
     * @return array<string, int>
     */
    private function manualShares(Wallet $wallet, Collection $others, int $balance, array $allocations): array
    {
        $shares = [];
        foreach ($allocations as $index => $allocation) {
            $target = $others->firstWhere('id', strtolower($allocation['wallet_id']));
            if ($target === null || $target->currency !== $wallet->currency) {
                throw WalletException::field("allocations.$index.wallet_id", 'Elige otra cartera propia, activa y de la misma divisa.');
            }
            if ($allocation['amount_minor'] > 0) {
                $shares[$target->id] = ($shares[$target->id] ?? 0) + $allocation['amount_minor'];
            }
        }
        if (array_sum($shares) !== $balance) {
            throw WalletException::field('allocations', 'El reparto debe sumar exactamente el saldo de la cartera.');
        }

        return $shares;
    }

    /**
     * @param  Collection<int, Wallet>  $others
     * @param  array{lender_wallet_id: string, lender_wallet_name: string, outstanding_minor: int}  $debt
     */
    private function moveDebt(User $user, Wallet $wallet, Collection $others, array $debt, int $balance, ?string $assigneeId): Transaction
    {
        $assignee = $assigneeId === null ? null : $others->firstWhere('id', strtolower($assigneeId));
        if ($assignee === null || $assignee->currency !== $wallet->currency) {
            throw WalletException::field('debt_assignee_wallet_id', 'Elige otra cartera propia, activa y de la misma divisa.');
        }
        $lenderId = $debt['lender_wallet_id'];
        if ($assignee->id === $lenderId && $balance < $debt['outstanding_minor']) {
            throw WalletException::field('debt_assignee_wallet_id', 'El saldo debe cubrir toda la deuda para cerrar la cartera a favor de su prestamista.');
        }
        $assigneeDebt = $this->debts->forUser($user->id)[$assignee->id] ?? null;
        if ($assignee->id !== $lenderId && $assigneeDebt !== null && $assigneeDebt['lender_wallet_id'] !== $lenderId) {
            throw WalletException::field('debt_assignee_wallet_id', $assignee->name.' ya debe dinero a otra cartera; sáldalo antes.');
        }
        if ($balance <= 0) {
            throw WalletException::field('mode', 'La cartera no tiene saldo: salda la deuda antes de eliminarla.');
        }
        $transaction = $this->transfer($user, $wallet, [$assignee->id => $balance]);
        WalletDebtEntry::query()->create([
            'user_id' => $user->id, 'borrower_wallet_id' => $wallet->id, 'lender_wallet_id' => $lenderId,
            'transaction_id' => $transaction->id, 'amount_minor' => -$debt['outstanding_minor'],
        ]);
        if ($assignee->id !== $lenderId) {
            WalletDebtEntry::query()->create([
                'user_id' => $user->id, 'borrower_wallet_id' => $assignee->id, 'lender_wallet_id' => $lenderId,
                'transaction_id' => $transaction->id, 'amount_minor' => $debt['outstanding_minor'],
            ]);
            if ($assigneeDebt === null) {
                $assignee->update(['debt_installment_minor' => $wallet->debt_installment_minor]);
            }
        }
        app(TransactionChanges::class)->execute($transaction, 'updated');

        return $transaction;
    }

    /** @param array<string, int> $shares */
    private function transfer(User $user, Wallet $wallet, array $shares): Transaction
    {
        $total = array_sum($shares);
        $entries = [['wallet_id' => $wallet->id, 'amount_minor' => -$total]];
        foreach ($shares as $walletId => $share) {
            $entries[] = ['wallet_id' => $walletId, 'amount_minor' => $share];
        }
        try {
            $transaction = $this->post->execute($user->id, [
                'kind' => Transaction::KIND_TRANSFER, 'concept' => 'Cierre de '.$wallet->name, 'amount_minor' => $total, 'entries' => $entries,
            ], 'automation');
        } catch (TransactionRejected $exception) {
            throw WalletException::field('allocations', $exception->getMessage());
        }

        return $transaction;
    }
}
