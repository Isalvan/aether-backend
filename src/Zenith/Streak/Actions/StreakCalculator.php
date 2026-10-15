<?php

namespace Zenith\Streak\Actions;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

class StreakCalculator
{
    /** @param array<array-key, string> $trainingDates
     * @param  array<array-key, string>  $protectionDates
     * @param  callable(string): int  $goalForWeek
     * @return array<string, mixed>
     */
    public function calculate(array $trainingDates, array $protectionDates, callable $goalForWeek, string $today): array
    {
        $trained = array_fill_keys(array_filter($trainingDates, static fn (string $date) => $date <= $today), true);
        $protected = array_diff_key(array_fill_keys(array_filter($protectionDates, static fn (string $date) => $date <= $today), true), $trained);
        $day = CarbonImmutable::parse($today, 'UTC');
        $currentStart = $day->startOfWeek(CarbonInterface::MONDAY);
        $goal = max(0, $goalForWeek($currentStart->toDateString()));
        $current = $this->week($currentStart, $trained, $protected, $goal, $today);
        $remaining = 7 - $day->dayOfWeekIso - (isset($trained[$today]) || isset($protected[$today]) ? 1 : 0) + 1;
        $needed = max(0, $current['effective_target'] - $current['training_days']);
        $alive = $needed <= $remaining;
        $dates = array_keys($trained + $protected);
        sort($dates, SORT_STRING);
        $firstStart = $dates === [] ? $currentStart : CarbonImmutable::parse($dates[0], 'UTC')->startOfWeek(CarbonInterface::MONDAY);
        $chain = 0;
        $best = 0;
        // Recorrido finito, sin consultas: un justificante futuro no amplía el historial.
        for ($start = $firstStart; $start->lte($currentStart); $start = $start->addWeek()) {
            $week = $start->eq($currentStart) ? $current : $this->week($start, $trained, $protected, max(0, $goalForWeek($start->toDateString())), $today);
            if (! $week['completed']) {
                $chain = 0;
            } elseif (! $week['bridge']) {
                $chain++;
            }
            $best = max($best, $chain);
        }
        $currentDays = 0;
        $currentWeeks = 0;
        if ($alive) {
            $currentDays = $current['training_days'];
            $currentWeeks = $current['completed'] && ! $current['bridge'] ? 1 : 0;
            for ($start = $currentStart->subWeek(); $start->gte($firstStart); $start = $start->subWeek()) {
                $week = $this->week($start, $trained, $protected, max(0, $goalForWeek($start->toDateString())), $today);
                if (! $week['completed']) {
                    break;
                }
                $currentDays += $week['training_days'];
                $currentWeeks += $week['bridge'] ? 0 : 1;
            }
        }

        return ['today' => $today, 'weekly_goal' => $goal, 'current_days' => $currentDays, 'current_weeks' => $currentWeeks, 'best_weeks' => $best,
            'current_week' => $current + ['needed' => $needed, 'remaining_days' => $remaining, 'alive' => $alive]];
    }

    /** @param array<string, bool> $trained
     * @param  array<string, bool>  $protected
     * @return array<string, mixed>
     */
    public function week(CarbonImmutable $start, array $trained, array $protected, int $goal, string $today): array
    {
        $trainingDays = 0;
        $protectedDays = 0;
        $days = [];
        for ($index = 0; $index < 7; $index++) {
            $date = $start->addDays($index)->toDateString();
            $training = isset($trained[$date]);
            $protection = isset($protected[$date]);
            $trainingDays += $training ? 1 : 0;
            $protectedDays += $protection ? 1 : 0;
            $days[] = ['date' => $date, 'trained' => $training, 'protected' => $protection, 'future' => $date > $today];
        }
        $target = max(0, $goal - $protectedDays);
        $bridge = $target === 0 && $trainingDays === 0;

        return ['week_start' => $start->toDateString(), 'training_days' => $trainingDays, 'protected_days' => $protectedDays,
            'effective_target' => $target, 'completed' => $bridge || $trainingDays >= $target, 'bridge' => $bridge, 'days' => $days];
    }
}
