<?php

namespace Flowt\Subscriptions\Actions;

use Flowt\Subscriptions\Exceptions\SubscriptionRejected;
use Flowt\Subscriptions\Models\Subscription;
use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;

class UpdateSubscription
{
    public function __construct(private SyncSubscriptionsWallet $sync, private RecordAuditEntry $audit) {}

    /** @param array<string, mixed> $data */
    public function execute(User $user, string $id, array $data): ?Subscription
    {
        return DB::transaction(function () use ($user, $id, $data): ?Subscription {
            $this->sync->lock($user->id);
            $subscription = Subscription::query()->where('user_id', $user->id)->whereKey($id)->lockForUpdate()->first();
            if ($subscription === null) {
                return null;
            }
            if (isset($data['currency']) && $data['currency'] !== $subscription->currency) {
                throw new SubscriptionRejected('La divisa de una suscripción no se puede cambiar.', 'currency');
            }
            $previous = $subscription->cancel_effective_date?->format('Y-m-d');
            $subscription->fill($data);
            SubscriptionValidation::execute($subscription);
            $subscription->save();
            $this->sync->execute($user->id);
            $current = $subscription->cancel_effective_date?->format('Y-m-d');
            if ($current !== $previous) {
                $this->audit->execute($current === null ? 'flowt.subscription.cancellation_removed' : 'flowt.subscription.cancellation_scheduled', $user, $subscription);
            }

            return $subscription->load('wallet');
        });
    }
}
