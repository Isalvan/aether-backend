<?php

namespace Flowt\Subscriptions\Actions;

use Flowt\Settings\Models\FlowtSettings;
use Flowt\Subscriptions\Exceptions\SubscriptionRejected;
use Flowt\Subscriptions\Models\Subscription;
use Flowt\Subscriptions\SubscriptionCalendar;
use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;

class CreateSubscription
{
    public function __construct(private SyncSubscriptionsWallet $sync, private RecordAuditEntry $audit) {}

    /**
     * historicalImport admite carteras archivadas y difiere sync al final del lote.
     *
     * @param  array<string, mixed>  $data
     */
    public function execute(User $user, array $data, bool $historicalImport = false): Subscription
    {
        return DB::transaction(function () use ($user, $data, $historicalImport): Subscription {
            $this->sync->lock($user->id);
            if (! $historicalImport && Subscription::query()->where('user_id', $user->id)->count() >= (int) config('flowt.max_subscriptions')) {
                throw new SubscriptionRejected('Se ha alcanzado el límite de suscripciones.', 'name');
            }
            $start = $data['start_date'] ?? SubscriptionCalendar::today($user->id);
            $subscription = new Subscription([
                'currency' => FlowtSettings::forUser($user->id)->base_currency,
                'start_date' => $start, 'payment_day' => (int) substr($start, 8, 2),
                'color' => Subscription::DEFAULT_COLOR, 'is_active' => true,
                ...$data, 'user_id' => $user->id,
            ]);
            SubscriptionValidation::execute($subscription, $historicalImport);
            $subscription->save();
            $wallet = $historicalImport ? null : ($this->sync->execute($user->id)[$subscription->currency] ?? null);
            if ($subscription->wallet_id === null && $wallet !== null) {
                $subscription->wallet_id = $wallet->id;
                SubscriptionValidation::execute($subscription);
                $subscription->save();
            }
            $this->audit->execute('flowt.subscription.created', $user, $subscription);

            app(NotifyChange::class)->execute($user->id, 'flowt', 'subscriptions', 'created', [$subscription->id]);

            return $subscription->load('wallet');
        });
    }
}
