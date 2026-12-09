<?php

namespace Zenith\Health\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Zenith\Health\Exceptions\HealthDayNotFound;
use Zenith\Health\Models\HealthDay;

class DeleteHealthDay
{
    public function execute(User $user, string $date): void
    {
        DB::transaction(function () use ($user, $date): void {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $entry = HealthDay::query()->where('user_id', $user->id)->where('day', $date)->lockForUpdate()->first() ?? throw new HealthDayNotFound;
            $entry->delete();
        });
    }
}
