<?php

namespace Zenith\BodyWeight\Actions;

use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Zenith\BodyWeight\Models\BodyWeightEntry;

class PutBodyWeight
{
    /** @param array<string, mixed> $data */
    public function execute(User $user, string $date, array $data): BodyWeightEntry
    {
        return DB::transaction(function () use ($user, $date, $data): BodyWeightEntry {
            // A stable parent row also serializes first inserts for an absent day.
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $entry = BodyWeightEntry::query()->where('user_id', $user->id)->where('log_date', $date)->lockForUpdate()->first() ?? new BodyWeightEntry;
            $entry->user_id = $user->id;
            $entry->log_date = Carbon::parse($date);
            $changes = Arr::only($data, ['weight_kg', 'note', 'measured_at']);
            if (isset($changes['measured_at'])) {
                $changes['measured_at'] = Carbon::parse($changes['measured_at'])->utc()->startOfSecond();
            }
            $entry->fill($changes);
            $entry->save();

            return $entry;
        });
    }
}
