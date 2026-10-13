<?php

namespace Zenith\Exercises\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Zenith\Exercises\Exceptions\SystemExerciseImmutable;
use Zenith\Exercises\Models\Exercise;

class DeleteExercise
{
    public function __construct(private GetExercise $get, private RecordAuditEntry $audit) {}

    public function execute(User $user, string $id): ?Exercise
    {
        return DB::transaction(function () use ($user, $id): ?Exercise {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $exercise = $this->get->execute($user->id, $id, true);
            if ($exercise->owner_user_id === null) {
                throw new SystemExerciseImmutable;
            }
            $used = DB::table('zenith_routine_slot_options as options')
                ->join('zenith_routine_slots as slots', 'slots.id', '=', 'options.routine_slot_id')
                ->join('zenith_routines as routines', 'routines.id', '=', 'slots.routine_id')
                ->where('routines.user_id', $user->id)->whereNull('routines.deleted_at')
                ->where('options.exercise_id', $exercise->id)->exists();
            if ($used) {
                $exercise->is_active = false;
                $exercise->save();
                $this->audit->execute('zenith.exercise.archived', $user, $exercise);

                return $exercise;
            }
            $exercise->delete();
            $this->audit->execute('zenith.exercise.deleted', $user, $exercise);

            return null;
        });
    }
}
