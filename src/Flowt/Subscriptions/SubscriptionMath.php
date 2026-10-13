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

    public static function nextCharge(Subscription $subscription, string $from, bool $includeFrom = true): string
    {
        $date = new DateTimeImmutable($from, new DateTimeZone('UTC'));
        $month = $date->modify('first day of this month');
        $start = $subscription->start_date;
        $anchor = (int) $start->format('Y') * 12 + (int) $start->format('n');
        $frequency = Subscription::FREQUENCY_MONTHS[$subscription->frequency];
        for ($i = 0; $i < 120; $i++) {
            $distance = (int) $month->format('Y') * 12 + (int) $month->format('n') - $anchor;
            if ($distance >= 0 && $distance % $frequency === 0) {
                $day = min($subscription->payment_day, (int) $month->format('t'));
                $charge = $month->setDate((int) $month->format('Y'), (int) $month->format('n'), $day)->format('Y-m-d');
                if ($charge > $from || ($includeFrom && $charge === $from)) {
                    return $charge;
                }
            }
            $month = $month->modify('+1 month');
        }

        return $date->modify('+10 years')->format('Y-m-d');
    }

    public static function isEffectivelyActive(Subscription $subscription, string $today): bool
    {
        return $subscription->is_active && ($subscription->cancel_effective_date === null
            || $subscription->cancel_effective_date->format('Y-m-d') > $today);
    }
}
