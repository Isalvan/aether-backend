<?php

namespace Zenith\Workouts\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Zenith\Compliance\Actions\EvaluateAffectedWeeks;
use Zenith\PersonalBests\Actions\RebuildPersonalBests;
use Zenith\Shared\Exceptions\ZenithException;
use Zenith\Shared\Support\ClientKey;
use Zenith\Workouts\Exceptions\WorkoutVersionConflict;
use Zenith\Workouts\Models\Workout;

class LogWorkout
{
    public function __construct(private CreateWorkoutHeader $header, private SaveWorkoutDocument $save, private CleanCompletedWorkout $clean, private RebuildPersonalBests $rebuild, private RecordAuditEntry $audit, private EvaluateAffectedWeeks $compliance, private GetWorkout $get, private DeleteWorkout $delete) {}

    /** @param array<string, mixed> $data */
    public function execute(User $user, array $data): Workout
    {
        return DB::transaction(function () use ($user, $data): Workout {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $existing = $this->header->existing($user->id, $data['client_id'] ?? null, ClientKey::requested($data));
            if ($existing !== null) {
                return $existing;
            }
            $replaces = $this->normalizeReplaces($data['replaces'] ?? []);
            // Fusión: comprobar existencia, estado y versión bajo bloqueo antes de escribir nada.
            foreach ($replaces as $replaced) {
                $target = $this->get->execute($user->id, $replaced['id'], true);
                if ($target->status === 'in_progress') {
                    throw new ZenithException('El entrenamiento en curso se debe cancelar antes de borrarlo.', 409);
                }
                if ($replaced['version'] !== null && $target->version !== $replaced['version']) {
                    throw new WorkoutVersionConflict($target->version);
                }
            }
            $workout = $this->header->execute($user->id, $data, true);
            $workout = $this->save->execute($workout, $data);
            $this->clean->execute($workout);
            $this->rebuild->execute($user->id, $workout->exercises->whereNotNull('exercise_id')->pluck('exercise_id')->all());
            $this->audit->execute('zenith.workout.logged', $user, $workout);
            $dates = [$workout->local_date->toDateString()];
            foreach ($replaces as $replaced) {
                $deletedDate = $this->delete->execute($user, $replaced['id'], false);
                if ($deletedDate !== null) {
                    $dates[] = $deletedDate;
                }
            }
            $this->compliance->execute($user->id, ...$dates);

            return $workout;
        });
    }

    /**
     * Admite UUID sueltos (clientes actuales) u objetos {id, version}.
     *
     * @return list<array{id: string, version: int|null}>
     */
    private function normalizeReplaces(mixed $replaces): array
    {
        if (! is_array($replaces)) {
            return [];
        }
        $items = [];
        foreach ($replaces as $item) {
            if (is_array($item)) {
                $items[] = [
                    'id' => strtolower((string) ($item['id'] ?? '')),
                    'version' => isset($item['version']) ? (int) $item['version'] : null,
                ];
            } else {
                $items[] = ['id' => strtolower((string) $item), 'version' => null];
            }
        }

        return $items;
    }
}
