<?php

namespace Flowt\Subscriptions\Actions;

use Flowt\Settings\Models\FlowtSettings;
use Flowt\Subscriptions\Exceptions\SubscriptionRejected;
use Flowt\Subscriptions\Models\Subscription;
use Flowt\Subscriptions\SubscriptionCalendar;
use Flowt\Subscriptions\SubscriptionMath;
use Flowt\Wallets\Models\Wallet;
use Platform\Identity\Models\User;

class SyncSubscriptionsWallet
{
    /** Dentro de la transacción del consumidor, antes de bloquear suscripciones. */
    public function lock(string $userId): void
    {
        User::query()->whereKey($userId)->lock('FOR NO KEY UPDATE')->firstOrFail();
        Wallet::query()->where('user_id', $userId)->orderBy('id')->lockForUpdate()->get();
    }

    public function execute(string $userId): ?Wallet
    {
        $this->lock($userId);
        $wallets = Wallet::query()->where('user_id', $userId)->orderBy('id')->get();
        $wallet = $wallets->firstWhere('wallet_type', 'subscriptions');
        $today = SubscriptionCalendar::today($userId);
        $subscriptions = Subscription::query()->where('user_id', $userId)->get();
        $needed = $subscriptions->contains(fn (Subscription $subscription): bool => $subscription->wallet_id === null && SubscriptionMath::isEffectivelyActive($subscription, $today));
        if ($wallet === null && $needed) {
            if ($wallets->count() >= (int) config('flowt.max_wallets')) {
                throw new SubscriptionRejected('Se ha alcanzado el límite de carteras.', 'wallet_id');
            }
            $wallet = Wallet::query()->create([
                'user_id' => $userId, 'name' => 'Suscripciones',
                'currency' => FlowtSettings::forUser($userId)->base_currency,
                'wallet_type' => 'subscriptions', 'allocation_type' => 'fixed',
                'fixed_allocation_minor' => 0, 'cap_at_goal' => false,
                'sort_order' => ($wallets->where('is_active', true)->max('sort_order') ?? -1) + 1,
            ]);
        }
        if ($wallet === null) {
            return null;
        }
        $active = $subscriptions->filter(fn (Subscription $subscription): bool => SubscriptionMath::isEffectivelyActive($subscription, $today)
            && ($subscription->wallet_id === null || $subscription->wallet_id === $wallet->id));
        // No combinar divisas distintas en una aportación de la cartera.
        if ($active->contains(fn (Subscription $subscription): bool => $subscription->currency !== $wallet->currency)) {
            throw new SubscriptionRejected('La cartera de suscripciones debe tener la misma divisa.', 'wallet_id');
        }
        $total = SubscriptionMath::monthlyTotalMinor($active);
        $wallet->fill([
            'allocation_type' => 'fixed', 'allocation_basis_points' => null,
            'fixed_allocation_minor' => $total, 'goal_amount_minor' => $total === 0 ? null : $total,
        ]);
        if ($wallet->isDirty()) {
            $wallet->save();
        }

        return $wallet;
    }
}
