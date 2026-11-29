<?php

namespace Zenith\Streak\Actions;

use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Zenith\Compliance\Actions\EvaluateAffectedWeeks;
use Zenith\Streak\Models\StreakProtection;

class PutProtection
{
    public function __construct(private EvaluateAffectedWeeks $compliance) {}

    /** @param array<string, mixed> $data */
    public function execute(User $user, string $date, array $data): StreakProtection
    {
        return DB::transaction(function () use ($user, $date, $data): StreakProtection {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $protection = StreakProtection::query()->where('user_id', $user->id)->where('protected_date', $date)->first() ?? new StreakProtection;
            $protection->user_id = $user->id;
            $protection->protected_date = Carbon::parse($date, 'UTC');
            $protection->fill(Arr::only($data, ['reason', 'zone', 'notes']));
            if ($protection->reason !== 'injury') {
                $protection->zone = null;
            }
            $protection->save();
            $this->compliance->execute($user->id, $date);

            return $protection;
        });
    }
}
