<?php

namespace Zenith\Planning\Actions;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Zenith\Planning\Models\TrainingSchedule;

class PlannedDaysForWeek
{
    public function execute(string $userId, string $date): int
    {
        return ($this->resolver($userId))($date);
    }

    /**
     * Carga el plan una sola vez para recorrer el historial sin consultas por semana.
     *
     * @return Closure(string): int
     */
    public function resolver(string $userId): Closure
    {
        $schedule = TrainingSchedule::query()->where('user_id', $userId)->where('kind', 'active')->with('days')->first();

        return static function (string $date) use ($schedule): int {
            if ($schedule === null) {
                return 0;
            }
            $monday = CarbonImmutable::parse($date, 'UTC')->startOfWeek(CarbonInterface::MONDAY)->toDateString();
            $week = ActiveScheduleWeek::calculate($schedule->start_date?->toDateString() ?? $monday, $monday, $schedule->weeks_count, $schedule->manual_active_week);

            return $schedule->days->where('week_index', $week)->count();
        };
    }
}
