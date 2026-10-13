<?php

namespace Zenith\Workouts\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Zenith\PersonalBests\Actions\RebuildPersonalBests;
use Zenith\Shared\Exceptions\ZenithException;
use Zenith\Workouts\Exceptions\WorkoutVersionConflict;
use Zenith\Workouts\Models\Workout;
use Zenith\Workouts\Models\WorkoutExercise;

class ReplaceWorkout
{
    public function __construct(private GetWorkout $get, private SaveWorkoutDocument $save, private RebuildPersonalBests $rebuild) {}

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
            $workout->version++;
            $workout = $this->save->execute($workout, $data);
            if ($workout->status === 'completed') {
                // Una sesión terminada es historial: corregirla no puede dejarla sin ninguna serie hecha.
                $done = $workout->exercises->contains(fn (WorkoutExercise $exercise): bool => $exercise->completedCount() > 0);
                if (! $done) {
                    throw ZenithException::invalid('exercises', 'Una sesión terminada debe conservar al menos una serie completada.');
                }
                $this->rebuild->execute($user->id, array_values(array_unique([...$affected, ...$workout->exercises->whereNotNull('exercise_id')->pluck('exercise_id')->all()])));
            }

            return $workout;
        });
    }
}
