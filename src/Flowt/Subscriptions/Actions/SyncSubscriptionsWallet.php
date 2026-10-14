<?php

namespace Flowt\Subscriptions\Actions;

use Flowt\Subscriptions\Exceptions\SubscriptionRejected;
use Flowt\Subscriptions\Models\Subscription;
use Flowt\Subscriptions\SubscriptionCalendar;
use Flowt\Subscriptions\SubscriptionMath;
use Flowt\Wallets\Models\Wallet;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;

class SyncSubscriptionsWallet
{
    /** Dentro de la transacción del consumidor, antes de bloquear suscripciones. */
    public function lock(string $userId): void
    {
        User::query()->whereKey($userId)->lock('FOR NO KEY UPDATE')->firstOrFail();
        Wallet::query()->where('user_id', $userId)->orderBy('id')->lockForUpdate()->get();
    }

    /**
     * Ajusta la cartera de suscripciones de cada divisa al total mensual vigente de sus suscripciones.
     * Devuelve las carteras por divisa.
     *
     * @return array<string, Wallet>
     */
    public function execute(string $userId): array
    {
        $this->lock($userId);
        $wallets = Wallet::query()->where('user_id', $userId)->orderBy('id')->get();
        $today = SubscriptionCalendar::today($userId);
        $active = Subscription::query()->where('user_id', $userId)->get()
            ->filter(fn (Subscription $subscription): bool => SubscriptionMath::isEffectivelyActive($subscription, $today));
        /** @var array<string, Wallet> $byCurrency */
        $byCurrency = [];
        foreach ($wallets->where('wallet_type', 'subscriptions')->where('is_active', true) as $wallet) {
            $byCurrency[$wallet->currency] ??= $wallet;
        }
        $count = $wallets->count();
        foreach ($active->whereNull('wallet_id')->pluck('currency')->unique()->sort() as $currency) {
            if (isset($byCurrency[$currency])) {
                continue;
            }
            if ($count >= (int) config('flowt.max_wallets')) {
                throw new SubscriptionRejected('Se ha alcanzado el límite de carteras.', 'wallet_id');
            }
            $byCurrency[$currency] = Wallet::query()->create([
                'user_id' => $userId, 'name' => 'Suscripciones', 'currency' => $currency,
                'wallet_type' => 'subscriptions', 'allocation_type' => 'fixed',
                'fixed_allocation_minor' => 0, 'cap_at_goal' => false,
                'sort_order' => ($wallets->where('is_active', true)->max('sort_order') ?? -1) + 1 + count($byCurrency),
            ]);
            app(NotifyChange::class)->execute($userId, 'flowt', 'wallets', 'created', [$byCurrency[$currency]->id]);
            $count++;
        }
        foreach ($byCurrency as $currency => $wallet) {
            // Cada cartera suma solo su divisa: las suyas y las automáticas de esa divisa.
            $total = SubscriptionMath::monthlyTotalMinor($active->filter(fn (Subscription $subscription): bool => $subscription->currency === $currency
                && ($subscription->wallet_id === null || $subscription->wallet_id === $wallet->id)));
            $wallet->fill([
                'allocation_type' => 'fixed', 'allocation_basis_points' => null,
                'fixed_allocation_minor' => $total, 'goal_amount_minor' => $total === 0 ? null : $total,
            ]);
            if ($wallet->isDirty()) {
                $wallet->save();
                app(NotifyChange::class)->execute($userId, 'flowt', 'wallets', 'updated', [$wallet->id]);
            }
        }

        return $byCurrency;
    }
}
