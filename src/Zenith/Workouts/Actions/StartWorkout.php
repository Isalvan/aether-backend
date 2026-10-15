<?php

namespace Zenith\Workouts\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Zenith\Shared\Exceptions\ZenithException;
use Zenith\Workouts\Exceptions\WorkoutAlreadyInProgress;
use Zenith\Workouts\Models\Workout;
use Zenith\Workouts\Models\WorkoutExercise;
use Zenith\Workouts\Models\WorkoutSet;

class StartWorkout
{
    public function __construct(private CreateWorkoutHeader $header) {}

    /** @param array<string, mixed> $data */
    public function execute(User $user, array $data): Workout
    {
        return DB::transaction(function () use ($user, $data): Workout {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $current = Workout::query()->where('user_id', $user->id)->where('status', 'in_progress')->first();
            if ($current !== null) {
                throw new WorkoutAlreadyInProgress($current->id);
            }
            $routine = $this->header->routine($user->id, $data['routine_id'] ?? null);
            if ($routine !== null && $routine->slots->count() > (int) config('zenith.max_exercises_per_workout')) {
                throw ZenithException::invalid('routine_id', 'La rutina supera el límite de ejercicios por entrenamiento.');
            }
            $workout = $this->header->execute($user->id, $data);
            foreach ($routine->slots ?? [] as $slot) {
                $source = $slot->options->first()?->exercise;
                if ($source === null) {
                    throw ZenithException::invalid('routine_id', 'La rutina contiene un ejercicio no disponible.');
                }
                if ($slot->sets->count() > (int) config('zenith.max_sets_per_exercise')) {
                    throw ZenithException::invalid('routine_id', 'La rutina supera el límite de series por ejercicio.');
                }
                $exercise = new WorkoutExercise(['notes' => $slot->notes]);
                $exercise->workout_id = $workout->id;
                $exercise->user_id = $user->id;
                $exercise->routine_slot_id = $slot->id;
                $exercise->exercise_id = $source->id;
                $exercise->position = $slot->position;
                $exercise->exercise_name_snapshot = $source->name;
                $exercise->muscle_code_snapshot = $source->muscle_code;
                $exercise->equipment_code_snapshot = $source->equipment_code;
                $exercise->save();
                foreach ($slot->sets as $planned) {
                    if ($planned->getAttribute('planned_drops') > (int) config('zenith.max_drops_per_set') || $planned->getAttribute('target_weight_kg') > 9999.99) {
                        throw ZenithException::invalid('routine_id', 'Una serie planificada supera los límites del entrenamiento.');
                    }
                    $set = new WorkoutSet([
                        'set_type' => $planned->getAttribute('set_type'), 'set_kind' => $planned->getAttribute('set_kind'),
                        'target_rpe' => $planned->getAttribute('target_rpe'), 'weight_kg' => $planned->getAttribute('target_weight_kg'),
                    ]);
                    $set->workout_exercise_id = $exercise->id;
                    $set->routine_set_id = $planned->id;
                    $set->position = $planned->position;
                    $set->save();
                    for ($di = 0; $di < $planned->getAttribute('planned_drops'); $di++) {
                        $drop = new WorkoutSet(['set_type' => $set->set_type]);
                        $drop->workout_exercise_id = $exercise->id;
                        $drop->parent_set_id = $set->id;
                        $drop->position = $di;
                        $drop->save();
                    }
                }
            }

            return $workout->load(Workout::RELATIONS);
        });
    }
}
