<?php

namespace Flowt\Subscriptions;

use Flowt\Subscriptions\Exceptions\TransactionSubscriptionRejected;
use Flowt\Subscriptions\Models\Subscription;
use Flowt\Transactions\Models\Transaction;

class TransactionSubscription
{
    public static function validate(string $userId, string $kind, ?string $id): ?string
    {
        if ($id === null) {
            return null;
        }
        $id = strtolower($id);
        if ($kind !== Transaction::KIND_EXPENSE || ! Subscription::query()->where('user_id', $userId)->whereKey($id)->exists()) {
            throw new TransactionSubscriptionRejected;
        }

        return $id;
    }
}
