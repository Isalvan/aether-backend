<?php

namespace Zenith\Exercises\Actions;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Zenith\Exercises\Models\Exercise;
use Zenith\Shared\Exceptions\ZenithException;

class CreateExercise
{
    public function __construct(private EnsureExerciseUnique $unique, private RecordAuditEntry $audit) {}

    /** @param array<string, mixed> $data */
    public function execute(User $user, array $data): Exercise
    {
        return DB::transaction(function () use ($user, $data): Exercise {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if (Exercise::query()->where('owner_user_id', $user->id)->count() >= config('zenith.max_custom_exercises')) {
                throw ZenithException::invalid('name', 'Se ha alcanzado el límite de ejercicios propios.');
            }
            $exercise = new Exercise(Arr::only($data, ['name', 'muscle_code', 'equipment_code']));
            $exercise->owner_user_id = $user->id;
            $exercise->rest = $data['rest'] ?? null;
            $exercise->normalized_name = Exercise::normalize($exercise->name);
            $this->unique->execute($exercise);
            $exercise->save();
            $this->audit->execute('zenith.exercise.created', $user, $exercise);

            return $exercise;
        });
    }
}
