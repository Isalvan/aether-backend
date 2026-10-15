<?php

namespace Zenith\Streak\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Platform\Accounts\Models\UserPreference;
use Platform\Identity\Models\User;
use Zenith\Planning\Actions\PlannedDaysForWeek;

class GetStreak
{
    public function __construct(private StreakCalculator $calculator, private PlannedDaysForWeek $plannedDays) {}

    /** @return array<string, mixed> */
    public function execute(string $userId): array
    {
        return DB::transaction(function () use ($userId): array {
            // Los escritores del plan, entrenamientos y justificantes bloquean la misma cuenta.
            User::query()->whereKey($userId)->sharedLock()->firstOrFail();
            $today = CarbonImmutable::now(UserPreference::forUser($userId)->timezone)->toDateString();
            $targets = DB::table('zenith_weekly_targets')->where('user_id', $userId)->where('week_start', '<=', $today)->pluck('goal', 'week_start')->all();
            $plannedDays = $this->plannedDays->resolver($userId);
            $goal = static fn (string $weekStart): int => isset($targets[$weekStart]) ? (int) $targets[$weekStart] : $plannedDays($weekStart);
            $trained = DB::table('zenith_workouts')->where('user_id', $userId)->where('status', 'completed')->where('session_type', 'strength')
                ->where('local_date', '<=', $today)->distinct()->pluck('local_date')->all();
            $protected = DB::table('zenith_streak_protections')->where('user_id', $userId)->where('protected_date', '<=', $today)->pluck('protected_date')->all();

            return $this->calculator->calculate($trained, $protected, $goal, $today);
        });
    }
}
