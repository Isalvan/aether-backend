<?php

namespace Zenith\Compliance\Actions;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Platform\Accounts\Models\UserPreference;
use Platform\Identity\Models\User;
use Zenith\Compliance\Models\WeeklyTarget;
use Zenith\Settings\Models\UserSettings;

class SnapshotWeeklyTarget
{
    public function execute(string $userId, ?string $date = null): WeeklyTarget
    {
        return DB::transaction(function () use ($userId, $date): WeeklyTarget {
            User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
            $now = CarbonImmutable::now(UserPreference::forUser($userId)->timezone);
            $start = ($date === null ? $now : CarbonImmutable::parse($date, $now->timezone))->startOfWeek(CarbonInterface::MONDAY)->startOfDay();
            // No fijar objetivos futuros: aún pueden cambiar los ajustes antes de ese lunes.
            if ($start->gt($now)) {
                throw new InvalidArgumentException('No se puede fijar el objetivo de una semana futura.');
            }

            return WeeklyTarget::query()->firstOrCreate(['user_id' => $userId, 'week_start' => $start->toDateString()], [
                'goal' => (int) (UserSettings::query()->whereKey($userId)->value('weekly_workout_goal') ?? 4),
            ]);
        });
    }
}
