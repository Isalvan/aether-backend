<?php

namespace Zenith\Workouts\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Zenith\Compliance\Actions\EvaluateAffectedWeeks;
use Zenith\PersonalBests\Actions\RebuildPersonalBests;
use Zenith\Shared\Exceptions\ZenithException;

class DeleteWorkout
{
    public function __construct(private GetWorkout $get, private RebuildPersonalBests $rebuild, private RecordAuditEntry $audit, private EvaluateAffectedWeeks $compliance) {}

    /** @return string|null Fecha local del entrenamiento completado borrado, para reevaluar cumplimiento al final de una fusión. */
    public function execute(User $user, string $id, bool $evaluateCompliance = true): ?string
    {
        return DB::transaction(function () use ($user, $id, $evaluateCompliance): ?string {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $workout = $this->get->execute($user->id, $id, true);
            if ($workout->status === 'in_progress') {
                throw new ZenithException('El entrenamiento en curso se debe cancelar antes de borrarlo.', 409);
            }
            $affected = $workout->exercises()->whereNotNull('exercise_id')->pluck('exercise_id')->all();
            $completedDate = $workout->status === 'completed' ? $workout->local_date->toDateString() : null;
            $workout->delete();
            // Rastro del borrado para la sincronización por cambios de la app (GET workouts/deleted).
            DB::table('zenith_workout_deletions')->insert([
                'user_id' => $user->id, 'workout_id' => $workout->id, 'client_id' => $workout->client_id, 'deleted_at' => now(),
            ]);
            $this->rebuild->execute($user->id, $affected);
            $this->audit->execute('zenith.workout.deleted', $user, $workout);
            if ($evaluateCompliance && $completedDate !== null) {
                $this->compliance->execute($user->id, $completedDate);
            }

            return $completedDate;
        });
    }
}
