<?php

namespace Flowt\Subscriptions\Actions;

use Flowt\Subscriptions\Models\Subscription;
use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;

class DeleteSubscription
{
    public function __construct(private SyncSubscriptionsWallet $sync, private RecordAuditEntry $audit) {}

    public function execute(User $user, string $id): bool
    {
        return DB::transaction(function () use ($user, $id): bool {
            $this->sync->lock($user->id);
            $subscription = Subscription::query()->where('user_id', $user->id)->whereKey($id)->lockForUpdate()->first();
            if ($subscription === null) {
                return false;
            }
            $subscription->delete();
            $this->sync->execute($user->id);
            $this->audit->execute('flowt.subscription.deleted', $user, $subscription);

            return true;
        });
    }
}
