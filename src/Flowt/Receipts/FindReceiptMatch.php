<?php

namespace Flowt\Receipts;

use Carbon\CarbonImmutable;
use Flowt\Transactions\Models\Transaction;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use Platform\Accounts\Models\UserPreference;

/**
 * Busca el gasto ya registrado (normalmente por el correo del banco) que corresponde a un ticket:
 * mismo importe (±1 céntimo) y divisa, fecha local a tres días o menos, contabilizado y sin ticket.
 * Si el comercio aparece en el concepto, gana; después, el más cercano en fecha.
 */
class FindReceiptMatch
{
    public function execute(string $userId, string $merchant, ?string $date, int $totalMinor, string $currency): ?Transaction
    {
        if ($date === null) {
            return null;
        }
        $timezone = UserPreference::forUser($userId)->timezone;
        $day = CarbonImmutable::parse($date, $timezone)->startOfDay();
        $candidates = Transaction::query()->where('user_id', $userId)
            ->where('kind', Transaction::KIND_EXPENSE)->where('status', Transaction::STATUS_POSTED)
            ->where('currency', $currency)->whereBetween('amount_minor', [$totalMinor - 1, $totalMinor + 1])
            ->where('occurred_at', '>=', $day->subDays(3)->utc()->toISOString())
            ->where('occurred_at', '<=', $day->addDays(3)->endOfDay()->utc()->toISOString())
            ->whereNotExists(fn (Builder $query) => $query->from('flowt_receipts')->whereColumn('flowt_receipts.transaction_id', 'flowt_transactions.id'))
            ->limit(50)->get();

        $name = self::normalize($merchant);
        $best = null;
        $bestKey = null;
        foreach ($candidates as $candidate) {
            $local = CarbonImmutable::parse($candidate->occurred_at)->setTimezone($timezone)->startOfDay();
            $key = [
                $name !== '' && str_contains(self::normalize($candidate->concept.' '.($candidate->original_concept ?? '')), $name) ? 0 : 1,
                (int) abs($day->diffInDays(CarbonImmutable::parse($local->toDateString(), $timezone), false)),
                $candidate->id,
            ];
            if ($bestKey === null || $key < $bestKey) {
                [$best, $bestKey] = [$candidate, $key];
            }
        }

        return $best;
    }

    public static function normalize(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii($text))));
    }
}
