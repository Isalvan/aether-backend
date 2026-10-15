<?php

namespace Zenith\Workouts\Actions;

use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Zenith\Exercises\Models\Exercise;
use Zenith\Shared\Exceptions\ZenithException;
use Zenith\Workouts\Models\Workout;
use Zenith\Workouts\Models\WorkoutExercise;
use Zenith\Workouts\Models\WorkoutSet;

class SaveWorkoutDocument
{
    public function __construct(private WorkoutDates $dates) {}

    /** Caller holds the account lock in a transaction.
     * @param  array<string, mixed>  $data
     */
    public function execute(Workout $workout, array $data): Workout
    {
        return $this->write($workout, $data, false);
    }

    /** Explicit import-only path: normalized completed history, preserving legacy snapshots.
     * Caller holds the account lock in a transaction; HTTP callers keep using execute().
     *
     * @param  array<string, mixed>  $data
     */
    public function importCompleted(Workout $workout, array $data): Workout
    {
        if ($workout->status !== 'completed') {
            throw new ZenithException('La importación requiere una sesión completada.');
        }

        return $this->write($workout, $data, true);
    }

    /** @param array<string, mixed> $data */
    private function write(Workout $workout, array $data, bool $importing): Workout
    {
        $workout->load('exercises.allSets');
        $oldExercises = $workout->exercises->keyBy('id');
        $oldSets = $workout->exercises->flatMap(fn (WorkoutExercise $exercise) => $exercise->allSets)->keyBy('id');
        $catalog = Exercise::visibleTo($workout->user_id)->withTrashed()->whereIn('id', array_column($data['exercises'], 'exercise_id'))->get()->keyBy('id');
        $existingCatalogIds = $workout->exercises->pluck('exercise_id')->all();
        $seenExercises = [];
        $seenSets = [];
        foreach ($data['exercises'] as $ei => $exerciseData) {
            $id = $exerciseData['id'] ?? null;
            $old = $id === null ? null : $oldExercises->get($id);
            if ($id !== null && ($old === null || in_array($id, $seenExercises, true))) {
                throw ZenithException::invalid("exercises.{$ei}.id", 'El ejercicio no pertenece al entrenamiento o está repetido.');
            }
            $seenExercises[] = $id;
            $exercise = $catalog->get($exerciseData['exercise_id']);
            if ($exercise === null || (! $importing && (! $exercise->is_active || $exercise->trashed()) && ! in_array($exercise->id, $existingCatalogIds, true))) {
                throw ZenithException::invalid("exercises.{$ei}.exercise_id", 'El ejercicio no está disponible para este entrenamiento.');
            }
            if ($old !== null && $old->exercise_id !== $exercise->id) {
                throw ZenithException::invalid("exercises.{$ei}.exercise_id", 'No se puede cambiar el ejercicio de una instantánea existente.');
            }
            foreach ($exerciseData['sets'] as $si => $setData) {
                $prefix = "exercises.{$ei}.sets.{$si}";
                $setId = $setData['id'] ?? null;
                $oldSet = $setId === null ? null : $oldSets->get($setId);
                if ($setId !== null && ($oldSet === null || $oldSet->workout_exercise_id !== $id || $oldSet->parent_set_id !== null || in_array($setId, $seenSets, true))) {
                    throw ZenithException::invalid($prefix.'.id', 'La serie no pertenece a este ejercicio o está repetida.');
                }
                $seenSets[] = $setId;
                if ($setData['set_kind'] === 'normal' && ($setData['drops'] ?? []) !== []) {
                    throw ZenithException::invalid($prefix.'.drops', 'Solo una serie dropset puede tener descensos.');
                }
                if ($setData['set_kind'] === 'dropset' && $setData['set_type'] === 'W') {
                    throw ZenithException::invalid($prefix.'.set_type', 'Una dropset no puede ser de calentamiento.');
                }
                foreach ($setData['drops'] ?? [] as $di => $dropData) {
                    $dropId = $dropData['id'] ?? null;
                    $oldDrop = $dropId === null ? null : $oldSets->get($dropId);
                    if ($dropId !== null && ($oldDrop === null || $oldDrop->parent_set_id !== $setId || $oldDrop->workout_exercise_id !== $id || in_array($dropId, $seenSets, true))) {
                        throw ZenithException::invalid($prefix.".drops.{$di}.id", 'El descenso no pertenece a esta serie o está repetido.');
                    }
                    $seenSets[] = $dropId;
                }
            }
        }
        if (isset($data['started_at'])) {
            $this->dates->start($workout, $data['started_at']);
        }
        // Free all unique positions before reordering retained rows (same pattern as routines).
        DB::table('zenith_workout_exercises')->where('workout_id', $workout->id)->update(['position' => DB::raw('-position - 1')]);
        if ($oldExercises->isNotEmpty()) {
            DB::table('zenith_workout_sets')->whereIn('workout_exercise_id', $oldExercises->keys()->all())->update(['position' => DB::raw('-position - 1')]);
        }
        foreach ([$oldExercises, $oldSets] as $models) {
            foreach ($models as $model) {
                $model->position = -$model->position - 1;
                $model->syncOriginalAttribute('position');
            }
        }
        $retainedExercises = [];
        $retainedSets = [];
        foreach ($data['exercises'] as $ei => $exerciseData) {
            $exercise = isset($exerciseData['id']) ? $oldExercises->get($exerciseData['id']) : new WorkoutExercise;
            if (! $exercise->exists) {
                $source = $catalog->get($exerciseData['exercise_id']);
                $exercise->exercise_id = $source->id;
                $exercise->exercise_name_snapshot = $importing ? $exerciseData['name'] : $source->name;
                $exercise->muscle_code_snapshot = $importing ? $exerciseData['muscle_code'] : $source->muscle_code;
                $exercise->equipment_code_snapshot = $importing ? $exerciseData['equipment_code'] : $source->equipment_code;
            }
            $exercise->workout_id = $workout->id;
            $exercise->user_id = $workout->user_id;
            $exercise->position = $ei;
            $exercise->notes = $exerciseData['notes'] ?? null;
            $exercise->save();
            $retainedExercises[] = $exercise->id;
            foreach ($exerciseData['sets'] as $si => $setData) {
                $set = isset($setData['id']) ? $oldSets->get($setData['id']) : new WorkoutSet;
                $wasCompleted = $set->reps > 0;
                $set->fill(['weight_kg' => null, 'reps' => null, 'rpe' => null, 'target_rpe' => null, ...Arr::only($setData, ['set_type', 'set_kind', ...WorkoutSet::VALUES])]);
                $set->workout_exercise_id = $exercise->id;
                $set->position = $si;
                if ($set->reps > 0) {
                    $set->completed_at = isset($setData['completed_at']) ? Carbon::parse($setData['completed_at'])->utc() : ($wasCompleted ? ($set->completed_at ?? now()) : now());
                } else {
                    $set->completed_at = null;
                }
                $set->save();
                $retainedSets[] = $set->id;
                foreach ($setData['drops'] ?? [] as $di => $dropData) {
                    $drop = isset($dropData['id']) ? $oldSets->get($dropData['id']) : new WorkoutSet;
                    $drop->fill(['weight_kg' => null, 'reps' => null, 'rpe' => null, 'target_rpe' => null, ...Arr::only($dropData, WorkoutSet::VALUES)]);
                    $drop->workout_exercise_id = $exercise->id;
                    $drop->parent_set_id = $set->id;
                    $drop->position = $di;
                    $drop->set_type = $set->set_type;
                    $drop->set_kind = 'normal';
                    $drop->completed_at = $importing ? $set->completed_at : null;
                    $drop->save();
                    $retainedSets[] = $drop->id;
                }
            }
        }
        if ($oldSets->isNotEmpty()) {
            WorkoutSet::query()->whereIn('id', $oldSets->keys()->all())->whereNotIn('id', $retainedSets)->delete();
        }
        WorkoutExercise::query()->where('workout_id', $workout->id)->whereNotIn('id', $retainedExercises)->delete();
        $workout->name = $data['name'];
        $workout->notes = $data['notes'] ?? null;
        $workout->save();

        return $workout->load(Workout::RELATIONS);
    }
}
