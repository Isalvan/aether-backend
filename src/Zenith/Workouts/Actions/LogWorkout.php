<?php

namespace Zenith\Workouts\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Zenith\Compliance\Actions\EvaluateAffectedWeeks;
use Zenith\PersonalBests\Actions\RebuildPersonalBests;
use Zenith\Workouts\Models\Workout;

class LogWorkout
{
    public function __construct(private CreateWorkoutHeader $header, private SaveWorkoutDocument $save, private CleanCompletedWorkout $clean, private RebuildPersonalBests $rebuild, private RecordAuditEntry $audit, private EvaluateAffectedWeeks $compliance, private DeleteWorkout $delete) {}

    /** @param array<string, mixed> $data */
    public function execute(User $user, array $data): Workout
    {
        return DB::transaction(function () use ($user, $data): Workout {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $existing = $this->header->existing($user->id, $data['client_id'] ?? null);
            if ($existing !== null) {
                return $existing;
            }
            $workout = $this->header->execute($user->id, $data, true);
            $workout = $this->save->execute($workout, $data);
            $this->clean->execute($workout);
            $this->rebuild->execute($user->id, $workout->exercises->whereNotNull('exercise_id')->pluck('exercise_id')->all());
            $this->audit->execute('zenith.workout.logged', $user, $workout);
            $this->compliance->execute($user->id, $workout->local_date->toDateString());
            // Fusión: si un sustituido no existe o está en curso, se revierte todo.
            foreach ($data['replaces'] ?? [] as $replaced) {
                $this->delete->execute($user, strtolower((string) $replaced));
            }

            return $workout;
        });
    }
}
