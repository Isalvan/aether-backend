<?php

namespace Flowt\Subscriptions;

use Carbon\CarbonImmutable;
use Platform\Accounts\Models\UserPreference;

class SubscriptionCalendar
{
    public static function today(string $userId): string
    {
        return CarbonImmutable::now(UserPreference::forUser($userId)->timezone)->format('Y-m-d');
    }
}
