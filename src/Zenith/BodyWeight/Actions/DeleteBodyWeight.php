<?php

namespace Zenith\BodyWeight\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Zenith\BodyWeight\Exceptions\BodyWeightNotFound;
use Zenith\BodyWeight\Models\BodyWeightEntry;

class DeleteBodyWeight
{
    public function execute(User $user, string $date): void
    {
        DB::transaction(function () use ($user, $date): void {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $entry = BodyWeightEntry::query()->where('user_id', $user->id)->where('log_date', $date)->lockForUpdate()->first() ?? throw new BodyWeightNotFound;
            $entry->delete();
        });
    }
}
