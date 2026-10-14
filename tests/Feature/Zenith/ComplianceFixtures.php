<?php

use Carbon\CarbonImmutable;
use Platform\Identity\Models\User;
use Zenith\Settings\Models\UserSettings;
use Zenith\Workouts\Models\Workout;

require_once __DIR__.'/WorkoutFixtures.php';

/** Ajuste inicial de prueba, anterior a las instantáneas del escenario. */
function complianceGoal(User $user, int $goal): void
{
    $settings = UserSettings::query()->find($user->id) ?? new UserSettings;
    $settings->user_id = $user->id;
    $settings->fill(['weekly_workout_goal' => $goal]);
    $settings->save();
}

/** Registro canónico mínimo; permite preparar el estado sin ejecutar las acciones bajo prueba. */
function complianceWorkout(User $user, string $date, string $status = 'completed', string $type = 'strength'): Workout
{
    $start = CarbonImmutable::parse($date.'T10:00:00Z');
    $workout = new Workout(['name' => 'Entrenamiento sintético']);
    $workout->user_id = $user->id;
    $workout->session_type = $type;
    $workout->status = $status;
    $workout->effort_scale = 'rpe';
    $workout->started_at = $start;
    $workout->completed_at = $status === 'completed' ? $start->addHour() : null;
    $workout->cancelled_at = $status === 'cancelled' ? $start->addHour() : null;
    $workout->local_date = CarbonImmutable::parse($date, 'UTC');
    $workout->save();

    return $workout;
}
