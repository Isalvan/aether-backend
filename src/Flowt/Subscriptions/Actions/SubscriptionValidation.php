<?php

namespace Flowt\Subscriptions\Actions;

use Flowt\Subscriptions\Exceptions\SubscriptionRejected;
use Flowt\Subscriptions\Models\Subscription;
use Flowt\Wallets\Models\Wallet;

class SubscriptionValidation
{
    /** historicalImport conserva vínculos históricos con carteras propias archivadas. */
    public static function execute(Subscription $subscription, bool $historicalImport = false): void
    {
        if ($subscription->user_amount_minor !== null && $subscription->user_amount_minor > $subscription->total_amount_minor) {
            throw new SubscriptionRejected('Mi parte no puede superar el importe total.', 'user_amount_minor');
        }
        if ($subscription->wallet_id !== null) {
            $subscription->wallet_id = strtolower($subscription->wallet_id);
            $wallet = Wallet::query()->where('user_id', $subscription->user_id)->whereKey($subscription->wallet_id)->first();
            if ($wallet === null || (! $wallet->is_active && ! $historicalImport) || $wallet->currency !== $subscription->currency) {
                throw new SubscriptionRejected('Elige una cartera propia, activa y de la misma divisa.', 'wallet_id');
            }
        }
    }
}
