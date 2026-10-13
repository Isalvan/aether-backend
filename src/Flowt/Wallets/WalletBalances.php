<?php

namespace Flowt\Wallets;

use Flowt\Transactions\Models\Transaction;
use Illuminate\Support\Facades\DB;

/**
 * Saldos de las carteras. El saldo de una cartera es la suma de sus asientos en movimientos
 * contabilizados; los anulados no cuentan. Es la única definición de saldo de Flowt.
 */
class WalletBalances
{
    /**
     * Saldo en unidades mínimas de cada cartera de la cuenta. Las carteras sin asientos no aparecen: su saldo es 0.
     *
     * @return array<string, int> Identificador de cartera => saldo.
     */
    public function forUser(string $userId): array
    {
        return DB::table('flowt_transaction_entries as e')
            ->join('flowt_transactions as t', 't.id', '=', 'e.transaction_id')
            ->where('e.user_id', $userId)
            ->where('t.status', Transaction::STATUS_POSTED)
            ->groupBy('e.wallet_id')
            ->selectRaw('e.wallet_id, SUM(e.amount_minor) AS balance_minor')
            ->pluck('balance_minor', 'wallet_id')
            ->map(fn (mixed $balance): int => (int) $balance)
            ->all();
    }

    public function forWallet(string $userId, string $walletId): int
    {
        return (int) DB::table('flowt_transaction_entries as e')
            ->join('flowt_transactions as t', 't.id', '=', 'e.transaction_id')
            ->where('e.user_id', $userId)
            ->where('e.wallet_id', $walletId)
            ->where('t.status', Transaction::STATUS_POSTED)
            ->sum('e.amount_minor');
    }

    /** Indica si la cartera tiene algún asiento, contabilizado o anulado. Una cartera con historia no se elimina. */
    public function hasHistory(string $walletId): bool
    {
        return DB::table('flowt_transaction_entries')->where('wallet_id', $walletId)->exists();
    }
}
