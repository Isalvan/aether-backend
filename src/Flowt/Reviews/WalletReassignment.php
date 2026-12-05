<?php

namespace Flowt\Reviews;

use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\Models\TransactionEntry;
use Flowt\Wallets\Models\Wallet;
use Flowt\Wallets\WalletBalances;
use Flowt\Wallets\WalletDebts;
use Illuminate\Support\Collection;

/**
 * Cambia de cartera un gasto ya contabilizado, como `reassignment` de Flowt: la nueva cartera paga el importe y la
 * antigua lo recupera hasta su tope; lo que no le cabe va a la cartera de resto (o la principal), también hasta su tope.
 * Se rechaza si alguna cartera implicada tiene deuda o reposición configurada, o si el dinero no cabe en ninguna.
 *
 * Los asientos son inmutables: el cambio se anota como asientos nuevos del mismo movimiento y se deshace con otros.
 */
class WalletReassignment
{
    public function __construct(private WalletBalances $balances, private WalletDebts $debts) {}

    /**
     * Debe llamarse con las carteras de la cuenta bloqueadas.
     *
     * @param  Collection<string, Wallet>  $wallets  Carteras de la cuenta por id.
     * @return array<string, int> Efecto por cartera (negativo paga, positivo recupera), sin ceros. Vacío si no cambia.
     */
    public function plan(Transaction $transaction, string $target, Collection $wallets): array
    {
        $old = ReviewFields::expenseWallet($transaction);
        if ($old === $target) {
            return [];
        }
        if ($old === null) {
            throw new ReviewRejected('missing_original_hucha', 'El gasto no sale de una sola cartera: cámbialo a mano.', 'wallet_id');
        }
        $source = $this->usable($wallets, $old);
        $destination = $this->usable($wallets, $target);
        if ($destination->currency !== $transaction->currency) {
            throw new ReviewRejected('currency_conflict', 'La cartera destino debe tener la divisa del movimiento.', 'wallet_id');
        }
        $amount = $transaction->amount_minor;
        $balances = $this->balances->forUser($transaction->user_id);
        $debts = $this->debts->forUser($transaction->user_id);
        $rejectDebt = function (Wallet $wallet) use ($debts): void {
            if (isset($debts[$wallet->id]) || $wallet->top_up_source_wallet_id !== null) {
                throw new ReviewRejected('unsupported_debt', 'El cambio de cartera con deuda o reposición necesita hacerse a mano.', 'wallet_id');
            }
        };
        $rejectDebt($source);
        $rejectDebt($destination);
        $deltas = [$target => -$amount];
        $capacity = function (string $id) use ($wallets, $balances, &$deltas, $amount): int {
            $wallet = $wallets->get($id);
            $goal = (int) $wallet->goal_amount_minor;

            return $wallet->cap_at_goal && $goal > 0 ? max(0, $goal - ($balances[$id] ?? 0) - ($deltas[$id] ?? 0)) : $amount;
        };
        $accepted = min($amount, $capacity($old));
        $deltas[$old] = ($deltas[$old] ?? 0) + $accepted;
        $overflow = $amount - $accepted;
        if ($overflow > 0) {
            $rank = fn (Wallet $wallet): int => $wallet->allocation_type === 'remainder' ? 0 : ($wallet->wallet_type === 'primary' ? 1 : 2);
            $rest = $wallets->filter(fn (Wallet $wallet): bool => $wallet->currency === $transaction->currency && self::takesExpenses($wallet))
                ->sortBy([fn (Wallet $a, Wallet $b): int => [$rank($a), $a->sort_order, $a->id] <=> [$rank($b), $b->sort_order, $b->id]])->first();
            if ($rest === null) {
                throw new ReviewRejected('unallocated_overflow', 'No hay ninguna cartera a la que mandar lo que no cabe.', 'wallet_id');
            }
            if ($rest->id === $target) {
                throw new ReviewRejected('unallocated_overflow', 'El excedente volvería a la cartera destino. Elige otra cartera.', 'wallet_id');
            }
            $rejectDebt($rest);
            $redirected = min($overflow, $capacity($rest->id));
            if ($redirected !== $overflow) {
                throw new ReviewRejected('unallocated_overflow', 'Las carteras no tienen hueco para conservar el saldo.', 'wallet_id');
            }
            $deltas[$rest->id] = ($deltas[$rest->id] ?? 0) + $redirected;
        }

        return array_filter($deltas, fn (int $delta): bool => $delta !== 0);
    }

    /** @param array<string, int> $deltas */
    public function apply(Transaction $transaction, array $deltas): void
    {
        foreach ($deltas as $walletId => $delta) {
            TransactionEntry::query()->create([
                'transaction_id' => $transaction->id, 'user_id' => $transaction->user_id, 'wallet_id' => $walletId, 'amount_minor' => $delta,
            ]);
        }
        $transaction->unsetRelation('entries');
    }

    /** Cartera activa válida para gastos bancarios: ni de metálico ni interna. */
    public static function takesExpenses(Wallet $wallet): bool
    {
        return $wallet->is_active && ! in_array($wallet->wallet_type, ['cash', 'internal'], true);
    }

    /** @param Collection<string, Wallet> $wallets */
    public function usable(Collection $wallets, string $id): Wallet
    {
        $wallet = $wallets->get(strtolower($id));
        if ($wallet === null || ! self::takesExpenses($wallet)) {
            throw new ReviewRejected('invalid_hucha', 'La cartera no existe, está archivada o no admite gastos externos.', 'wallet_id');
        }

        return $wallet;
    }
}
