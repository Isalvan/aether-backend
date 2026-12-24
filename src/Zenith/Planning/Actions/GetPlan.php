<?php

namespace Zenith\Planning\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Platform\Accounts\Models\UserPreference;
use Platform\Identity\Models\User;
use Zenith\Planning\Models\TrainingSchedule;
use Zenith\Workouts\Models\Workout;

class GetPlan
{
    public function __construct(private PlanVersions $versions, private EffectivePlan $effectivePlan) {}

    public function today(string $userId): string
    {
        return CarbonImmutable::now(UserPreference::forUser($userId)->timezone)->toDateString();
    }

    /** @return array<string, mixed> */
    public function execute(string $userId, ?string $date = null): array
    {
        $today = $this->today($userId);
        $date ??= $today;
        $this->effectivePlan->promoteDue($userId, $today);

        return DB::transaction(function () use ($userId, $date, $today): array {
            User::query()->whereKey($userId)->sharedLock()->firstOrFail();
            $schedule = TrainingSchedule::query()->where('user_id', $userId)->where('kind', 'active')->with('days.routine')->first();
            $plan = $schedule?->payload($date) ?? ['weeks_count' => 1, 'start_date' => $today, 'manual_active_week' => null,
                'weeks' => [(object) array_fill(0, 7, null)], 'deload_weeks' => [], 'active_week_index' => 0, 'updated_at' => null];

            // Cambio que entra en vigor un lunes futuro; hasta entonces rige el plan de arriba.
            return $plan + ['pending' => $this->versions->pending($userId)?->payload($date)];
        });
    }

    /** @return array<string, mixed> */
    public function day(string $userId, ?string $date = null): array
    {
        $date ??= $this->today($userId);
        $plan = $this->execute($userId, $date);
        $day = CarbonImmutable::parse($date, 'UTC')->dayOfWeek;
        $week = (array) $plan['weeks'][$plan['active_week_index']];

        return ['date' => $date, 'day_of_week' => $day, 'active_week_index' => $plan['active_week_index'], 'routine' => $week[$day],
            'completed' => Workout::query()->where('user_id', $userId)->where('status', 'completed')->where('session_type', 'strength')->where('local_date', $date)->exists()];
    }
}
