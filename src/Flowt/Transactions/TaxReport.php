<?php

namespace Flowt\Transactions;

use Carbon\CarbonImmutable;
use Flowt\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Platform\Accounts\Models\UserPreference;

/**
 * Carpeta de la Renta: los movimientos de un año natural, en la zona horaria de la cuenta, agrupados por tipo de marca.
 */
class TaxReport
{
    /**
     * @return array{year: int, pending_confirmation: int, groups: list<array{kind: string, label: string, section: string, currency: string, income_minor: int, expense_minor: int, transactions: list<array{id: string, kind: string, concept: string, amount_minor: int, occurred_at: string, source: string}>}>}
     */
    public function forYear(string $userId, int $year): array
    {
        $timezone = UserPreference::forUser($userId)->timezone;
        $from = CarbonImmutable::create($year, 1, 1, 0, 0, 0, $timezone)->utc();
        $to = CarbonImmutable::create($year + 1, 1, 1, 0, 0, 0, $timezone)->utc();
        $transactions = Transaction::query()->where('user_id', $userId)
            ->where('status', Transaction::STATUS_POSTED)
            ->whereIn('kind', [Transaction::KIND_INCOME, Transaction::KIND_EXPENSE])
            ->where('occurred_at', '>=', $from->toISOString())->where('occurred_at', '<', $to->toISOString())
            ->where(fn (Builder $marked) => $marked->whereIn('tax_kind', TaxKind::values())
                ->orWhere(fn (Builder $suggested) => $suggested->whereNull('tax_kind')->whereNotNull('suggested_tax_kind')))
            ->orderBy('occurred_at')->orderBy('id')->get();

        $groups = [];
        $pending = 0;
        foreach ($transactions as $transaction) {
            $kind = TaxKind::effective($transaction);
            if ($kind === null) {
                continue;
            }
            $source = $transaction->tax_kind !== null ? 'user' : 'ai';
            if ($source === 'ai') {
                $pending++;
            }
            $key = $kind->value.'|'.$transaction->currency;
            $groups[$key] ??= [
                'kind' => $kind->value, 'label' => $kind->label(), 'section' => $kind->section(), 'currency' => $transaction->currency,
                'income_minor' => 0, 'expense_minor' => 0, 'transactions' => [],
            ];
            $groups[$key][$transaction->kind === Transaction::KIND_INCOME ? 'income_minor' : 'expense_minor'] += $transaction->amount_minor;
            $groups[$key]['transactions'][] = [
                'id' => $transaction->id, 'kind' => $transaction->kind, 'concept' => $transaction->concept,
                'amount_minor' => $transaction->amount_minor, 'occurred_at' => $transaction->occurred_at->copy()->utc()->toISOString(),
                'source' => $source,
            ];
        }
        $order = array_flip(TaxKind::values());
        $groups = array_values($groups);
        usort($groups, fn (array $a, array $b): int => [$order[$a['kind']], $a['currency']] <=> [$order[$b['kind']], $b['currency']]);

        return ['year' => $year, 'pending_confirmation' => $pending, 'groups' => $groups];
    }
}
