<?php

use Platform\Identity\Models\User;
use Zenith\Planning\Models\TrainingSchedule;
use Zenith\Planning\Models\TrainingScheduleDay;

require_once __DIR__.'/WorkoutFixtures.php';

/** @return array<string, mixed> */
function planDocument(?string $routineId = null): array
{
    return ['weeks_count' => 2, 'start_date' => '2026-10-12', 'manual_active_week' => null,
        'weeks' => [(object) ['1' => $routineId, '3' => $routineId], (object) ['0' => $routineId, '6' => $routineId]]];
}

/**
 * Plan inicial de prueba, anterior a cualquier escritura o instantánea del escenario.
 *
 * @param  list<int>  $goals
 */
function fixtureTrainingPlan(User $user, array $goals, string $startDate = '2026-10-12', ?int $manualWeek = null): TrainingSchedule
{
    $routine = fixtureZenithRoutine($user);
    $schedule = TrainingSchedule::query()->where('user_id', $user->id)->where('kind', 'active')->first() ?? new TrainingSchedule;
    $schedule->user_id = $user->id;
    $schedule->kind = 'active';
    $schedule->fill(['weeks_count' => count($goals), 'start_date' => $startDate, 'manual_active_week' => $manualWeek]);
    $schedule->save();
    $schedule->days()->delete();
    foreach ($goals as $week => $goal) {
        for ($day = 0; $day < $goal; $day++) {
            $scheduledDay = new TrainingScheduleDay;
            $scheduledDay->schedule_id = $schedule->id;
            $scheduledDay->week_index = $week;
            $scheduledDay->day_of_week = $day;
            $scheduledDay->routine_id = $routine->id;
            $scheduledDay->save();
        }
    }

    return $schedule->load('days');
}
