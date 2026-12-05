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

    /** Cuenta los días con rutina válida de la semana de $date en un plan ya cargado con `days.routine`. */
    public function forSchedule(?TrainingSchedule $schedule, string $date): int
    {
        if ($schedule === null) {
            return 0;
        }
        $monday = CarbonImmutable::parse($date, 'UTC')->startOfWeek(CarbonInterface::MONDAY)->toDateString();
        $week = ActiveScheduleWeek::calculate($schedule->start_date?->toDateString() ?? $monday, $monday, $schedule->weeks_count, $schedule->manual_active_week);
        $count = 0;
        foreach ($schedule->validAssignments() as $assignment) {
            if ($assignment['week_index'] === $week) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Fechas (AAAA-MM-DD) de los días con rutina del plan activo en la semana de $date, en orden.
     *
     * @return list<string>
     */
    public function dates(string $userId, string $date): array
    {
        $schedule = TrainingSchedule::query()
            ->where('user_id', $userId)
            ->where('kind', 'active')
            ->with(TrainingSchedule::validDaysRelation($userId))
            ->first();
        if ($schedule === null) {
            return [];
        }
        $monday = CarbonImmutable::parse($date, 'UTC')->startOfWeek(CarbonInterface::MONDAY);
        $week = ActiveScheduleWeek::calculate($schedule->start_date?->toDateString() ?? $monday->toDateString(), $monday->toDateString(), $schedule->weeks_count, $schedule->manual_active_week);
        // day_of_week: 0 domingo … 6 sábado.
        $dates = $schedule->days->where('week_index', $week)
            ->map(fn ($day): string => $monday->addDays(($day->day_of_week + 6) % 7)->toDateString())->unique()->sort()->values()->all();

        return $dates;
    }

    /**
     * Carga el plan una sola vez para recorrer el historial sin consultas por semana.
     *
     * @return Closure(string): int
     */
    public function resolver(string $userId): Closure
    {
        $schedule = TrainingSchedule::query()
            ->where('user_id', $userId)
            ->where('kind', 'active')
            ->with(TrainingSchedule::validDaysRelation($userId))
            ->first();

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
