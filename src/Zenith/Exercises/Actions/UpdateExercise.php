<?php

namespace Zenith\Exercises\Actions;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Zenith\Exercises\Exceptions\SystemExerciseImmutable;
use Zenith\Exercises\Models\Exercise;
use Zenith\Shared\Exceptions\ZenithException;

class UpdateExercise
{
    public function __construct(private GetExercise $get, private EnsureExerciseUnique $unique, private RecordAuditEntry $audit) {}

    /** @param array<string, mixed> $changes */
    public function execute(User $user, string $id, array $changes): Exercise
    {
        return DB::transaction(function () use ($user, $id, $changes): Exercise {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $exercise = $this->get->execute($user->id, $id, true);
            if ($exercise->owner_user_id === null) {
                throw new SystemExerciseImmutable;
            }
            $wasActive = $exercise->is_active;
            $exercise->fill(Arr::only($changes, ['name', 'muscle_code', 'equipment_code', 'is_active']));
            if (array_key_exists('rest', $changes)) {
                $exercise->rest = $changes['rest'];
            }
            $exercise->normalized_name = Exercise::normalize($exercise->name);
            if (mb_strlen($exercise->normalized_name, 'UTF-8') > Exercise::MAX_NORMALIZED_LENGTH) {
                throw ZenithException::invalid('name', 'El nombre normalizado no puede superar '.Exercise::MAX_NORMALIZED_LENGTH.' caracteres.');
            }
            $this->unique->execute($exercise);
            $exercise->save();
            if ($wasActive && ! $exercise->is_active) {
                $this->audit->execute('zenith.exercise.archived', $user, $exercise);
            }

            return $exercise;
        });
    }
}
