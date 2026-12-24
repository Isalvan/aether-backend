<?php

namespace Flowt\Transactions;

use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\WalletBalances;
use Illuminate\Support\Collection;
use Platform\Accounts\Models\UserPreference;

/**
 * Ingresos y gastos contabilizados entre dos fechas locales, agrupados por categoría, mes o cartera.
 *
 * Las transferencias, los ajustes y los movimientos internos no cuentan. Con fechas, cada movimiento cuenta por su
 * importe neto: lo que no está compensado (un gasto que te devuelven entero no cuenta, y su devolución tampoco).
 * Sin fechas es el histórico bruto de Flowt (`stats/{uid}`): todo lo contabilizado por su importe. Nunca mezcla divisas.
 */
class TransactionSummary
{
    public const GROUPS = ['category', 'month', 'wallet'];

    public function __construct(private TransactionCompensations $compensations) {}

    /**
     * @param  string|null  $from  Fecha local AAAA-MM-DD, incluida; null con $to null para el histórico bruto.
     * @param  string|null  $to  Fecha local AAAA-MM-DD, incluida.
     * @return array{from: string|null, to: string|null, group_by: string|null, totals: list<array{currency: string, income_minor: int, expense_minor: int, balance_minor: int, income_count: int, expense_count: int}>, groups: list<array{key: string|null, label: string, currency: string, income_minor: int, expense_minor: int, count: int}>}
     */
    public function between(string $userId, ?string $from, ?string $to, ?string $groupBy = null): array
    {
        $timezone = UserPreference::forUser($userId)->timezone;
        $historical = $from === null || $to === null;

        $totals = [];
        $groups = [];
        $query = Transaction::query()->where('user_id', $userId)->where('status', Transaction::STATUS_POSTED)
            ->whereIn('kind', [Transaction::KIND_INCOME, Transaction::KIND_EXPENSE])->where('is_internal', false);
        if (! $historical) {
            $start = CarbonImmutable::parse($from, $timezone)->startOfDay();
            $end = CarbonImmutable::parse($to, $timezone)->addDay()->startOfDay();
            $query->where('occurred_at', '>=', $start->utc()->toISOString())->where('occurred_at', '<', $end->utc()->toISOString());
        }
        $query->with(['category', 'entries.wallet'])
            ->orderBy('occurred_at')->orderBy('id')
            ->chunk(500, function (Collection $chunk) use ($userId, $groupBy, $timezone, $historical, &$totals, &$groups): void {
                $compensations = $historical ? [] : $this->compensations->forTransactions($userId, $chunk);
                /** @var Transaction $transaction */
                foreach ($chunk as $transaction) {
                    $net = $compensations[$transaction->id]['available_minor'] ?? $transaction->amount_minor;
                    if ($net <= 0) {
                        continue;
                    }
                    $income = $transaction->kind === Transaction::KIND_INCOME;
                    $field = $income ? 'income_minor' : 'expense_minor';
                    $currency = $transaction->currency;
                    $totals[$currency] ??= ['currency' => $currency, 'income_minor' => 0, 'expense_minor' => 0, 'balance_minor' => 0, 'income_count' => 0, 'expense_count' => 0];
                    $totals[$currency][$field] = WalletBalances::sum([$totals[$currency][$field], $net]);
                    $totals[$currency][$income ? 'income_count' : 'expense_count']++;
                    if ($groupBy === null) {
                        continue;
                    }
                    foreach ($this->keys($transaction, $groupBy, $net, $timezone) as [$key, $label, $amount]) {
                        $id = $currency.'|'.($key ?? '');
                        $groups[$id] ??= ['key' => $key, 'label' => $label, 'currency' => $currency, 'income_minor' => 0, 'expense_minor' => 0, 'count' => 0];
                        $groups[$id][$field] = WalletBalances::sum([$groups[$id][$field], $amount]);
                        $groups[$id]['count']++;
                    }
                }
            });

        foreach ($totals as &$total) {
            $total['balance_minor'] = WalletBalances::sum([$total['income_minor'], -$total['expense_minor']]);
        }
        unset($total);
        ksort($totals);
        $groups = array_values($groups);
        usort($groups, fn (array $a, array $b): int => $groupBy === 'month'
            ? [$a['currency'], $a['key']] <=> [$b['currency'], $b['key']]
            : [$a['currency'], $b['expense_minor'], $b['income_minor'], $a['label']] <=> [$b['currency'], $a['expense_minor'], $a['income_minor'], $b['label']]);

        return ['from' => $historical ? null : $from, 'to' => $historical ? null : $to, 'group_by' => $groupBy, 'totals' => array_values($totals), 'groups' => $groups];
    }

    /**
     * Grupo o grupos a los que suma un movimiento. Por cartera, los apuntes conservan el signo relativo al tipo de movimiento.
     *
     * @return list<array{0: string|null, 1: string, 2: int}>
     */
    private function keys(Transaction $transaction, string $groupBy, int $net, string $timezone): array
    {
        if ($groupBy === 'month') {
            $month = $transaction->occurred_at->copy()->setTimezone($timezone)->format('Y-m');

            return [[$month, $month, $net]];
        }
        if ($groupBy === 'category') {
            if ($transaction->category_id === null) {
                return [[null, 'Sin categoría', $net]];
            }

            return [[$transaction->category->id, $transaction->category->label, $net]];
        }

        $entries = $transaction->netEntries();
        if ($entries === []) {
            return [[null, 'Sin cartera', $net]];
        }
        $direction = $transaction->kind === Transaction::KIND_INCOME ? 1 : -1;
        $gross = $transaction->amount_minor;
        $last = array_key_last($entries);
        $result = [];
        $cumulative = 0;
        $assigned = 0;
        foreach ($entries as $index => $entry) {
            // Redondear el acumulado reparte los céntimos sin invertir el signo de ningún apunte.
            $cumulative = WalletBalances::sum([$cumulative, $direction * $entry->amount_minor]);
            $rounded = match (true) {
                $index === $last => $net,
                $net === $gross => $cumulative,
                default => BigInteger::of($cumulative)->multipliedBy($net)->quotient($gross)->toInt(),
            };
            $result[] = [$entry->wallet_id, $entry->wallet->name ?? 'Cartera', $rounded - $assigned];
            $assigned = $rounded;
        }

        return $result;
    }
}
