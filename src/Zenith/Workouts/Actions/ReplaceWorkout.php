<?php

namespace Zenith\Workouts\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Zenith\Compliance\Actions\EvaluateAffectedWeeks;
use Zenith\PersonalBests\Actions\RebuildPersonalBests;
use Zenith\Shared\Exceptions\ZenithException;
use Zenith\Workouts\Exceptions\WorkoutVersionConflict;
use Zenith\Workouts\Models\Workout;
use Zenith\Workouts\Models\WorkoutExercise;

class ReplaceWorkout
{
    public function __construct(private GetWorkout $get, private WorkoutDates $dates, private SaveWorkoutDocument $save, private RebuildPersonalBests $rebuild, private EvaluateAffectedWeeks $compliance) {}

    /** @param array<string, mixed> $data */
    public function execute(User $user, string $id, array $data): Workout
    {
        return DB::transaction(function () use ($user, $id, $data): Workout {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $workout = $this->get->execute($user->id, $id, true);
            if ($workout->session_type !== 'strength' || $workout->status === 'cancelled') {
                throw new ZenithException('Este entrenamiento no admite un documento de fuerza.', 409);
            }
            if ($workout->version !== $data['version']) {
                throw new WorkoutVersionConflict($workout->version);
            }
            $affected = $workout->exercises()->whereNotNull('exercise_id')->pluck('exercise_id')->all();
            $previousDate = $workout->local_date->toDateString();
            if ($workout->status !== 'completed') {
                // En una sesión en curso el fin lo pone POST /complete; aquí se ignora, como antes.
                unset($data['completed_at']);
            }
            if (isset($data['completed_at'])) {
                // Validate the new pair, without comparing the new start to the old finish.
                $workout->completed_at = null;
                $this->dates->start($workout, $data['started_at'] ?? $workout->started_at->toISOString());
                $this->dates->end($workout, $data['completed_at']);
                unset($data['started_at']);
            }
            if (array_key_exists('routine_name', $data)) {
                $workout->routine_name = $data['routine_name'] === null || $data['routine_name'] === '' ? null : $data['routine_name'];
            }
            $workout->version++;
            $workout = $this->save->execute($workout, $data);
            if ($workout->status === 'completed') {
                // Una sesión terminada es historial: corregirla no puede dejarla sin ninguna serie hecha.
                $done = $workout->exercises->contains(fn (WorkoutExercise $exercise): bool => $exercise->completedCount() > 0);
                if (! $done) {
                    throw ZenithException::invalid('exercises', 'Una sesión terminada debe conservar al menos una serie completada.');
                }
                $this->rebuild->execute($user->id, array_values(array_unique([...$affected, ...$workout->exercises->whereNotNull('exercise_id')->pluck('exercise_id')->all()])));
                $this->compliance->execute($user->id, $previousDate, $workout->local_date->toDateString());
            }

            return $workout;
        });
    }
}
