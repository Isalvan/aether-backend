<?php

namespace Zenith\Workouts\Actions;

use Illuminate\Support\Carbon;
use Platform\Accounts\Models\UserPreference;
use Zenith\Shared\Exceptions\ZenithException;
use Zenith\Workouts\Models\Workout;

class WorkoutDates
{
    public function start(Workout $workout, string $value, bool $recent = false): void
    {
        $start = Carbon::parse($value)->utc();
        if ($start->isFuture() || ($recent && $start->lt(now()->subHours((int) config('zenith.max_workout_hours'))))) {
            throw ZenithException::invalid('started_at', 'El inicio debe ser pasado y estar dentro del intervalo permitido.');
        }
        // Changing the account timezone alone must not rewrite the stored calendar day.
        if (! $workout->exists || ! $workout->started_at->equalTo($start)) {
            $workout->local_date = $start->copy()->setTimezone(UserPreference::forUser($workout->user_id)->timezone)->startOfDay();
        }
        $workout->started_at = $start;
        if ($workout->completed_at !== null && ($start->gt($workout->completed_at) || $start->diffInSeconds($workout->completed_at) > (int) config('zenith.max_workout_hours') * 3600)) {
            throw ZenithException::invalid('started_at', 'El inicio debe ser anterior al fin registrado y respetar la duración máxima.');
        }
    }

    public function end(Workout $workout, string $value): void
    {
        $end = Carbon::parse($value)->utc();
        if ($end->isFuture() || $end->lt($workout->started_at) || $workout->started_at->diffInSeconds($end) > (int) config('zenith.max_workout_hours') * 3600) {
            throw ZenithException::invalid('completed_at', 'El fin debe ser pasado, posterior al inicio y respetar la duración máxima.');
        }
        $workout->completed_at = $end;
    }
}
