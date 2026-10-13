<?php

namespace Zenith\Streak\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Platform\Accounts\Models\UserPreference;
use Platform\Identity\Models\User;
use Zenith\Settings\Models\UserSettings;

class GetStreak
{
    public function __construct(private StreakCalculator $calculator) {}

    /** @return array<string, mixed> */
    public function execute(string $userId): array
    {
        return DB::transaction(function () use ($userId): array {
            // Todos los escritores de entrenamientos y justificantes usan el mismo bloqueo de cuenta.
            User::query()->whereKey($userId)->sharedLock()->firstOrFail();
            $today = CarbonImmutable::now(UserPreference::forUser($userId)->timezone)->toDateString();
            $goal = (int) (UserSettings::query()->whereKey($userId)->value('weekly_workout_goal') ?? 4);
            $trained = DB::table('zenith_workouts')->where('user_id', $userId)->where('status', 'completed')->where('session_type', 'strength')
                ->where('local_date', '<=', $today)->distinct()->pluck('local_date')->all();
            $protected = DB::table('zenith_streak_protections')->where('user_id', $userId)->where('protected_date', '<=', $today)->pluck('protected_date')->all();

            return $this->calculator->calculate($trained, $protected, $goal, $today);
        });
    }
}
