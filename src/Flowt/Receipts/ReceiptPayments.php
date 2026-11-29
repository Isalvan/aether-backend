<?php

namespace Flowt\Receipts;

use Carbon\CarbonImmutable;
use Flowt\Receipts\Models\Receipt;
use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\TransactionCompensations;
use Platform\Accounts\Models\UserPreference;

/**
 * Quién ha devuelto ya su parte de un ticket y qué ingresos (los Bizum de vuelta) parecen la parte de alguien.
 * Mismas reglas que la aplicación Flowt: una persona ha pagado si el gasto está compensado por un ingreso por su
 * importe exacto; un ingreso salda a una sola persona y, si su concepto la nombra, gana.
 */
class ReceiptPayments
{
    public const WINDOW_DAYS = 30;

    public function __construct(private TransactionCompensations $compensations) {}

    /** @return list<int> Índices de las personas que ya han pagado. */
    public function paid(Transaction $expense, Receipt $receipt): array
    {
        if (($receipt->people ?? []) === []) {
            return [];
        }

        return self::paidFromLinks($receipt, $this->compensations->forTransactions($expense->user_id, [$expense])[$expense->id]['compensations'] ?? []);
    }

    /**
     * Igual que paid() con las compensaciones del gasto ya cargadas (listados).
     *
     * @param  list<array{transaction_id: string, concept: string, kind: string, amount_minor: int}>  $links
     * @return list<int>
     */
    public static function paidFromLinks(Receipt $receipt, array $links): array
    {
        $people = $receipt->people ?? [];
        if ($people === []) {
            return [];
        }
        $payments = [];
        foreach ($links as $link) {
            $indices = array_keys(array_filter($people, fn (array $person): bool => ! $person['is_me'] && $person['amount_minor'] === $link['amount_minor']));
            $named = array_values(array_filter($indices, fn (int $index): bool => self::names($link['concept'], $people[$index]['name'])));
            $payments[] = ['id' => $link['transaction_id'], 'indices' => $named === [] ? $indices : $named, 'named' => $named !== []];
        }
        usort($payments, fn (array $a, array $b): int => [! $a['named'], $a['id']] <=> [! $b['named'], $b['id']]);
        $paid = [];
        foreach ($payments as $payment) {
            foreach ($payment['indices'] as $index) {
                if (! in_array($index, $paid, true)) {
                    $paid[] = $index;
                    break;
                }
            }
        }
        sort($paid);

        return $paid;
    }

    /**
     * Ingresos contabilizados de los 30 días siguientes al gasto cuyo importe es la parte de alguien que aún no ha pagado.
     * Confianza alta si el concepto nombra a la persona, media si su importe es único y baja si varias personas deben lo mismo.
     *
     * @return list<array{person: int, name: string, amount_minor: int, confidence: string, reason: string, transaction: array{id: string, concept: string, amount_minor: int, occurred_at: string}}>
     */
    public function suggestions(Transaction $expense, Receipt $receipt): array
    {
        $people = $receipt->people ?? [];
        $paid = $this->paid($expense, $receipt);
        $pending = array_filter($people, fn (array $person, int $index): bool => ! $person['is_me'] && $person['amount_minor'] > 0 && ! in_array($index, $paid, true), ARRAY_FILTER_USE_BOTH);
        if ($pending === []) {
            return [];
        }
        $linked = array_column($this->compensations->forTransactions($expense->user_id, [$expense])[$expense->id]['compensations'] ?? [], 'transaction_id');
        $timezone = UserPreference::forUser($expense->user_id)->timezone;
        $day = CarbonImmutable::parse($expense->occurred_at)->setTimezone($timezone)->startOfDay();
        $amounts = array_values(array_unique(array_column($pending, 'amount_minor')));
        $query = Transaction::query()->where('user_id', $expense->user_id)
            ->where('occurred_at', '>=', $day->utc()->toISOString())
            ->where('occurred_at', '<=', $day->addDays(self::WINDOW_DAYS)->endOfDay()->utc()->toISOString())
            ->whereIn('amount_minor', $amounts)->whereNotIn('id', $linked);
        $this->compensations->constrainCompensable($query, $expense);
        $incomes = $query->orderBy('occurred_at')->orderBy('id')->limit(100)->get();

        $suggestions = [];
        foreach ($incomes as $income) {
            $matches = array_keys(array_filter($pending, fn (array $person): bool => $person['amount_minor'] === $income->amount_minor));
            $named = array_values(array_filter($matches, fn (int $index): bool => self::names($income->concept, $people[$index]['name'])));
            $person = count($named) === 1 ? $named[0] : $matches[0];
            $suggestions[] = [
                'person' => $person, 'name' => $people[$person]['name'], 'amount_minor' => $income->amount_minor,
                'confidence' => count($named) === 1 ? 'high' : (count($matches) === 1 ? 'medium' : 'low'),
                'reason' => "Parte de {$people[$person]['name']} del ticket de {$receipt->merchant}",
                'transaction' => [
                    'id' => $income->id, 'concept' => $income->concept, 'amount_minor' => $income->amount_minor,
                    'occurred_at' => $income->occurred_at->copy()->utc()->toISOString(),
                ],
            ];
        }
        $rank = ['high' => 0, 'medium' => 1, 'low' => 2];
        usort($suggestions, fn (array $a, array $b): int => [$rank[$a['confidence']], $a['transaction']['occurred_at'], $a['transaction']['id']]
            <=> [$rank[$b['confidence']], $b['transaction']['occurred_at'], $b['transaction']['id']]);

        return $suggestions;
    }

    private static function names(string $concept, string $name): bool
    {
        $normalized = FindReceiptMatch::normalize($name);

        return $normalized !== '' && str_contains(' '.FindReceiptMatch::normalize($concept).' ', ' '.$normalized.' ');
    }
}
