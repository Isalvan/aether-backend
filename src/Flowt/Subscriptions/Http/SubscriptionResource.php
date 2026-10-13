<?php

namespace Flowt\Subscriptions\Http;

use Flowt\Subscriptions\Models\Subscription;
use Flowt\Subscriptions\SubscriptionMath;

class SubscriptionResource
{
    /** @return array<string, mixed> */
    public static function make(Subscription $subscription, string $today): array
    {
        $active = SubscriptionMath::isEffectivelyActive($subscription, $today);

        // Un cobro en la fecha de baja o posterior ya no se producirá.
        $next = $active ? SubscriptionMath::nextCharge($subscription, $today) : null;
        if ($next !== null && $subscription->cancel_effective_date !== null && $next >= $subscription->cancel_effective_date->format('Y-m-d')) {
            $next = null;
        }

        return [
            'id' => $subscription->id, 'name' => $subscription->name,
            'total_amount_minor' => $subscription->total_amount_minor,
            'user_amount_minor' => $subscription->user_amount_minor, 'currency' => $subscription->currency,
            'frequency' => $subscription->frequency, 'start_date' => $subscription->start_date->format('Y-m-d'),
            'payment_day' => $subscription->payment_day, 'category' => $subscription->category, 'color' => $subscription->color,
            'is_active' => $subscription->is_active, 'cancel_effective_date' => $subscription->cancel_effective_date?->format('Y-m-d'),
            'effectively_active' => $active, 'wallet_id' => $subscription->wallet_id, 'wallet_name' => $subscription->wallet?->name,
            'monthly_equivalent_minor' => SubscriptionMath::monthlyTotalMinor([$subscription]),
            'next_charge_date' => $next,
            'created_at' => $subscription->created_at->copy()->utc()->toISOString(),
            'updated_at' => $subscription->updated_at->copy()->utc()->toISOString(),
        ];
    }
}
