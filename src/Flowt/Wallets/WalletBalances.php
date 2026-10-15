<?php

namespace Flowt\Wallets;

use Flowt\Transactions\Models\Transaction;
use Illuminate\Support\Facades\DB;
use OverflowException;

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
            ->selectRaw('e.wallet_id, SUM(e.amount_minor)::text AS balance_minor')
            ->pluck('balance_minor', 'wallet_id')
            ->map(fn (mixed $balance): int => self::exact($balance))
            ->all();
    }

    public function forWallet(string $userId, string $walletId): int
    {
        return self::exact(DB::table('flowt_transaction_entries as e')
            ->join('flowt_transactions as t', 't.id', '=', 'e.transaction_id')
            ->where('e.user_id', $userId)
            ->where('e.wallet_id', $walletId)
            ->where('t.status', Transaction::STATUS_POSTED)
            ->selectRaw('COALESCE(SUM(e.amount_minor), 0)::text AS balance_minor')
            ->value('balance_minor'));
    }

    /** Indica si la cartera tiene algún asiento, contabilizado o anulado. Una cartera con historia no se elimina. */
    public function hasHistory(string $walletId): bool
    {
        return DB::table('flowt_transaction_entries')->where('wallet_id', $walletId)->exists();
    }

    /**
     * Suma exacta de importes ya exactos. Nunca devuelve un valor en coma flotante.
     *
     * @param  iterable<int>  $amounts
     */
    public static function sum(iterable $amounts): int
    {
        $total = 0;
        foreach ($amounts as $amount) {
            $total += $amount;
            // PHP convierte a float al desbordar un entero: se detecta y se rechaza.
            // @phpstan-ignore function.alreadyNarrowedType (el análisis no modela el desbordamiento)
            if (! is_int($total)) {
                throw new OverflowException('La suma de saldos supera el rango exacto admitido.');
            }
        }

        return $total;
    }

    /**
     * Convierte el resultado de SUM (numeric de PostgreSQL, recibido como texto) sin pasar por coma
     * flotante y sin truncar. Hasta 18 cifras cabe siempre en un entero de 64 bits.
     */
    private static function exact(mixed $value): int
    {
        $text = (string) ($value ?? '0');
        if (preg_match('/^-?\d{1,18}$/', $text) !== 1) {
            throw new OverflowException('Un saldo supera el rango exacto admitido.');
        }

        return (int) $text;
    }
}
