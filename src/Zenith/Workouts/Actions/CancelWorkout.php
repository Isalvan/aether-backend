<?php

namespace Zenith\Workouts\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Zenith\Shared\Exceptions\ZenithException;
use Zenith\Workouts\Models\Workout;

class CancelWorkout
{
    public function __construct(private GetWorkout $get, private RecordAuditEntry $audit) {}

    public function execute(User $user, string $id): Workout
    {
        return DB::transaction(function () use ($user, $id): Workout {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $workout = $this->get->execute($user->id, $id, true);
            if ($workout->status !== 'in_progress') {
                throw new ZenithException('Solo se puede cancelar un entrenamiento en curso.', 409);
            }
            $workout->status = 'cancelled';
            $workout->cancelled_at = now();
            $workout->version++;
            $workout->save();
            $this->audit->execute('zenith.workout.cancelled', $user, $workout);

            return $workout->load(Workout::RELATIONS);
        });
    }
}
