<?php

namespace Zenith\Exercises\Actions;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Zenith\Exercises\Models\Exercise;
use Zenith\Shared\Exceptions\ZenithException;
use Zenith\Shared\Support\ClientKey;

class CreateExercise
{
    public function __construct(private EnsureExerciseUnique $unique, private RecordAuditEntry $audit) {}

    /** @param array<string, mixed> $data */
    public function execute(User $user, array $data): Exercise
    {
        return DB::transaction(function () use ($user, $data): Exercise {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $requested = ClientKey::requested($data);
            $already = ClientKey::existing(Exercise::class, 'owner_user_id', $user->id, $requested);
            if ($already !== null) {
                return $already;
            }
            if (Exercise::query()->where('owner_user_id', $user->id)->count() >= config('zenith.max_custom_exercises')) {
                throw ZenithException::invalid('name', 'Se ha alcanzado el límite de ejercicios propios.');
            }
            $exercise = new Exercise(Arr::only($data, ['name', 'muscle_code', 'equipment_code']));
            $exercise->owner_user_id = $user->id;
            if ($requested !== null) {
                $exercise->id = $requested;
            }
            $exercise->rest = $data['rest'] ?? null;
            $exercise->normalized_name = Exercise::normalize($exercise->name);
            if (mb_strlen($exercise->normalized_name, 'UTF-8') > Exercise::MAX_NORMALIZED_LENGTH) {
                throw ZenithException::invalid('name', 'El nombre normalizado no puede superar '.Exercise::MAX_NORMALIZED_LENGTH.' caracteres.');
            }
            $this->unique->execute($exercise);
            $exercise->save();
            $this->audit->execute('zenith.exercise.created', $user, $exercise);

            return $exercise;
        });
    }
}
