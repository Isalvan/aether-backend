<?php

namespace Flowt\Banks;

use Flowt\Transactions\Models\FinancialAccount;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\WalletBalances;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use OverflowException;

class BankBalances
{
    /**
     * @param  iterable<FinancialAccount>  $banks
     * @return array<string, array{estimated_balance_minor: int|null, movements_since_anchor: int}>
     */
    public function forBanks(string $userId, iterable $banks): array
    {
        $anchors = [];
        $result = [];
        foreach ($banks as $bank) {
            $anchors[$bank->id] = $bank->anchor_balance_minor;
            $result[$bank->id] = ['estimated_balance_minor' => $bank->anchor_balance_minor, 'movements_since_anchor' => 0];
        }
        if ($result === []) {
            return [];
        }
        $rows = DB::table('flowt_transactions as t')
            ->join('flowt_financial_accounts as b', 'b.id', '=', 't.financial_account_id')
            ->where('t.user_id', $userId)->where('b.user_id', $userId)->whereIn('b.id', array_keys($result))
            ->where('t.status', Transaction::STATUS_POSTED)->whereIn('t.kind', [Transaction::KIND_INCOME, Transaction::KIND_EXPENSE])
            ->whereNotNull('b.anchor_balance_minor')->whereColumn('t.occurred_at', '>', 'b.anchored_at')
            // Un banco no suma movimientos de otra divisa: no hay conversión.
            ->whereColumn('t.currency', 'b.currency')
            ->where(function (Builder $query) use ($userId): void {
                $query->where('t.kind', Transaction::KIND_EXPENSE)->orWhereNotExists(function (Builder $cash) use ($userId): void {
                    $cash->selectRaw('1')->from('flowt_transaction_entries as e')
                        ->join('flowt_wallets as w', 'w.id', '=', 'e.wallet_id')
                        ->whereColumn('e.transaction_id', 't.id')->where('e.user_id', $userId)->where('w.user_id', $userId)
                        ->where('w.wallet_type', 'cash');
                });
            })
            ->groupBy('b.id')->selectRaw("b.id, SUM(CASE WHEN t.kind = 'income' THEN t.amount_minor ELSE -t.amount_minor END)::text AS delta_minor, COUNT(*) AS movement_count")
            ->get();
        foreach ($rows as $row) {
            if (preg_match('/^-?\d{1,18}$/D', (string) $row->delta_minor) !== 1) {
                throw new OverflowException('Un saldo bancario supera el rango exacto admitido.');
            }
            $result[$row->id] = [
                'estimated_balance_minor' => WalletBalances::sum([$anchors[$row->id] ?? 0, (int) $row->delta_minor]),
                'movements_since_anchor' => (int) $row->movement_count,
            ];
        }

        return $result;
    }
}
