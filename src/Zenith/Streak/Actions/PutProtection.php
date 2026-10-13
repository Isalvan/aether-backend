<?php

namespace Zenith\Streak\Actions;

use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Zenith\Streak\Models\StreakProtection;

class PutProtection
{
    /** @param array<string, mixed> $data */
    public function execute(User $user, string $date, array $data): StreakProtection
    {
        return DB::transaction(function () use ($user, $date, $data): StreakProtection {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $protection = StreakProtection::query()->where('user_id', $user->id)->where('protected_date', $date)->first() ?? new StreakProtection;
            $protection->user_id = $user->id;
            $protection->protected_date = Carbon::parse($date, 'UTC');
            $protection->fill(Arr::only($data, ['reason', 'notes']));
            $protection->save();

            return $protection;
        });
    }
}
