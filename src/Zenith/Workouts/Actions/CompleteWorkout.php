<?php

namespace Zenith\Workouts\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Zenith\Compliance\Actions\EvaluateAffectedWeeks;
use Zenith\PersonalBests\Actions\RebuildPersonalBests;
use Zenith\PersonalBests\Actions\WorkoutPersonalBests;
use Zenith\Shared\Exceptions\ZenithException;
use Zenith\Workouts\Exceptions\WorkoutVersionConflict;
use Zenith\Workouts\Models\Workout;

class CompleteWorkout
{
    public function __construct(private GetWorkout $get, private WorkoutDates $dates, private CleanCompletedWorkout $clean, private RebuildPersonalBests $rebuild, private WorkoutPersonalBests $bests, private RecordAuditEntry $audit, private EvaluateAffectedWeeks $compliance) {}

    /** @param array<string, mixed> $data
     * @return array{workout: Workout, personal_bests: list<array<string, mixed>>}
     */
    public function execute(User $user, string $id, array $data): array
    {
        return DB::transaction(function () use ($user, $id, $data): array {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $workout = $this->get->execute($user->id, $id, true);
            if ($workout->status !== 'in_progress' || $workout->session_type !== 'strength') {
                throw new ZenithException('Solo se puede completar un entrenamiento de fuerza en curso.', 409);
            }
            if ($workout->version !== $data['version']) {
                throw new WorkoutVersionConflict($workout->version);
            }
            $before = $this->bests->before($user->id);
            $this->dates->end($workout, $data['completed_at'] ?? now()->toISOString());
            $this->clean->execute($workout);
            $workout->status = 'completed';
            $workout->version++;
            $workout->save();
            $this->rebuild->execute($user->id, $workout->exercises->whereNotNull('exercise_id')->pluck('exercise_id')->all());
            $this->audit->execute('zenith.workout.completed', $user, $workout);
            $this->compliance->execute($user->id, $workout->local_date->toDateString());

            return ['workout' => $workout, 'personal_bests' => $this->bests->beaten($workout, $before)];
        });
    }
}
