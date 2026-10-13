<?php

namespace Zenith\Streak\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Zenith\Streak\Exceptions\ProtectionNotFound;
use Zenith\Streak\Models\StreakProtection;

class DeleteProtection
{
    public function execute(User $user, string $date): void
    {
        DB::transaction(function () use ($user, $date): void {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $protection = StreakProtection::query()->where('user_id', $user->id)->where('protected_date', $date)->first() ?? throw new ProtectionNotFound;
            $protection->delete();
        });
    }
}
