<?php

namespace Flowt\Subscriptions;

use DateTimeImmutable;
use DateTimeZone;
use Flowt\Subscriptions\Models\Subscription;

class SubscriptionMath
{
    public static function twelfths(Subscription $subscription): int
    {
        return $subscription->userAmountMinor() * intdiv(12, Subscription::FREQUENCY_MONTHS[$subscription->frequency]);
    }

    /** @param iterable<Subscription> $subscriptions */
    public static function monthlyTotalMinor(iterable $subscriptions): int
    {
        $sum = self::yearlyTotalMinor($subscriptions);

        return intdiv(2 * $sum + 12, 24);
    }

    /** @param iterable<Subscription> $subscriptions */
    public static function yearlyTotalMinor(iterable $subscriptions): int
    {
        $sum = 0;
        foreach ($subscriptions as $subscription) {
            $sum += self::twelfths($subscription);
        }

        return $sum;
    }

    /**
     * Primer cobro en o después de `$from` que cae en un mes del ciclo y nunca antes de la fecha de inicio.
     * A diferencia de la app original, no devuelve fechas anteriores al inicio ni una fecha ficticia de respaldo.
     */
    public static function nextCharge(Subscription $subscription, string $from, bool $includeFrom = true): string
    {
        $start = $subscription->start_date->format('Y-m-d');
        $anchor = (int) substr($start, 0, 4) * 12 + (int) substr($start, 5, 2) - 1;
        $frequency = Subscription::FREQUENCY_MONTHS[$subscription->frequency];
        if ($from < $start) {
            [$from, $includeFrom] = [$start, true];
        }
        $index = (int) substr($from, 0, 4) * 12 + (int) substr($from, 5, 2) - 1;
        $index += ($frequency - ($index - $anchor) % $frequency) % $frequency;
        for (; ; $index += $frequency) {
            [$year, $month] = [intdiv($index, 12), $index % 12 + 1];
            $day = min($subscription->payment_day, (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month), new DateTimeZone('UTC')))->format('t'));
            $charge = sprintf('%04d-%02d-%02d', $year, $month, $day);
            if ($charge > $from || ($includeFrom && $charge === $from)) {
                return $charge;
            }
        }
    }

    public static function isEffectivelyActive(Subscription $subscription, string $today): bool
    {
        return $subscription->is_active && ($subscription->cancel_effective_date === null
            || $subscription->cancel_effective_date->format('Y-m-d') > $today);
    }
}
