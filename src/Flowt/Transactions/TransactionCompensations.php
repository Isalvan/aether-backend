<?php

namespace Flowt\Transactions;

use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\WalletBalances;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

class TransactionCompensations
{
    /**
     * Una sola consulta para los totales y los enlaces del lote. Nunca incluye movimientos ajenos o anulados.
     *
     * @param  iterable<Transaction>  $transactions
     * @return array<string, array{compensated_minor: int, available_minor: int, compensations: list<array{transaction_id: string, concept: string, kind: string, amount_minor: int}>}>
     */
    public function forTransactions(string $userId, iterable $transactions): array
    {
        $result = [];
        foreach ($transactions as $transaction) {
            if ($transaction->user_id === $userId) {
                $result[$transaction->id] = [
                    'compensated_minor' => 0, 'available_minor' => $transaction->amount_minor, 'compensations' => [],
                ];
            }
        }
        if ($result === []) {
            return [];
        }

        $ids = array_keys($result);
        $links = $this->activeLinks($userId)
            ->where(fn (QueryBuilder $query) => $query->whereIn('c.income_transaction_id', $ids)->orWhereIn('c.expense_transaction_id', $ids))
            ->orderBy('c.id')
            ->get(['c.income_transaction_id', 'c.expense_transaction_id', 'c.amount_minor', 'i.concept as income_concept', 'e.concept as expense_concept']);

        foreach ($links as $link) {
            $amount = (int) $link->amount_minor;
            foreach ([
                [$link->income_transaction_id, $link->expense_transaction_id, $link->expense_concept, Transaction::KIND_EXPENSE],
                [$link->expense_transaction_id, $link->income_transaction_id, $link->income_concept, Transaction::KIND_INCOME],
            ] as [$id, $otherId, $concept, $kind]) {
                if (! isset($result[$id])) {
                    continue;
                }
                $result[$id]['compensated_minor'] = WalletBalances::sum([$result[$id]['compensated_minor'], $amount]);
                $result[$id]['available_minor'] -= $amount;
                $result[$id]['compensations'][] = [
                    'transaction_id' => $otherId, 'concept' => $concept, 'kind' => $kind, 'amount_minor' => $amount,
                ];
            }
        }

        return $result;
    }

    /** Filtra antes de paginar: SUM se evalúa como numeric exacto en PostgreSQL. */
    public function constrainCompensable(Builder $query, Transaction $base): void
    {
        $total = $this->activeLinks($base->user_id)
            ->where(fn (QueryBuilder $links) => $links
                ->whereColumn('c.income_transaction_id', 'flowt_transactions.id')
                ->orWhereColumn('c.expense_transaction_id', 'flowt_transactions.id'))
            ->selectRaw('COALESCE(SUM(c.amount_minor), 0)');

        $query->where('status', Transaction::STATUS_POSTED)
            ->where('kind', $base->kind === Transaction::KIND_INCOME ? Transaction::KIND_EXPENSE : Transaction::KIND_INCOME)
            ->where('currency', $base->currency)
            ->whereRaw('flowt_transactions.amount_minor > ('.$total->toSql().')', $total->getBindings());
    }

    private function activeLinks(string $userId): QueryBuilder
    {
        return DB::table('flowt_transaction_compensations as c')
            ->join('flowt_transactions as i', 'i.id', '=', 'c.income_transaction_id')
            ->join('flowt_transactions as e', 'e.id', '=', 'c.expense_transaction_id')
            ->where('c.user_id', $userId)->where('i.user_id', $userId)->where('e.user_id', $userId)
            ->where('i.status', Transaction::STATUS_POSTED)->where('e.status', Transaction::STATUS_POSTED)
            ->where('i.kind', Transaction::KIND_INCOME)->where('e.kind', Transaction::KIND_EXPENSE)
            ->whereColumn('i.currency', 'e.currency');
    }
}
