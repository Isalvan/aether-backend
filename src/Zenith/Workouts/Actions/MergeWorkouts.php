<?php

namespace Zenith\Workouts\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Zenith\Shared\Exceptions\ZenithException;
use Zenith\Workouts\Exceptions\WorkoutVersionConflict;
use Zenith\Workouts\Models\Workout;

/**
 * Fusiona dos entrenamientos de fuerza terminados en uno nuevo, con la misma regla que la aplicación:
 * agrupa los ejercicios, alinea las series efectivas por orden y, si las dos sesiones tienen una serie
 * distinta en la misma posición, se queda con la de más volumen (con empate, la del primero).
 *
 * El fusionado empieza en el inicio más temprano y termina en el fin más tardío. Si se piden, los originales
 * se borran en la misma transacción: o queda todo hecho o no cambia nada.
 */
class MergeWorkouts
{
    public const MAX_NOTES = 5000;

    public function __construct(private GetWorkout $get, private CreateWorkoutHeader $header, private LogWorkout $log) {}

    /**
     * @param  array{0: string, 1: string}  $ids
     * @param  array<string, int>  $versions  Versión esperada de cada original, por identificador.
     * @return array{workout: Workout, conflicts: int, deleted: list<string>}
     */
    public function execute(User $user, array $ids, array $versions = [], ?string $name = null, ?string $notes = null, bool $deleteOriginals = false, ?string $clientId = null): array
    {
        return DB::transaction(function () use ($user, $ids, $versions, $name, $notes, $deleteOriginals, $clientId): array {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $existing = $this->header->existing($user->id, $clientId);
            if ($existing !== null) {
                return ['workout' => $existing, 'conflicts' => 0, 'deleted' => []];
            }
            [$a, $b] = array_map(function (string $id) use ($user, $versions): Workout {
                $workout = $this->get->execute($user->id, $id, true);
                if (isset($versions[$id]) && $versions[$id] !== $workout->version) {
                    throw new WorkoutVersionConflict($workout->version);
                }
                if ($workout->session_type !== 'strength' || $workout->status !== 'completed') {
                    throw new ZenithException('Solo se pueden fusionar entrenamientos de fuerza terminados.', 422);
                }

                return $workout->load('exercises.allSets');
            }, $ids);

            [$exercises, $conflicts] = $this->exercises($a, $b);
            if ($exercises === []) {
                throw new ZenithException('No hay ejercicios que fusionar.', 422);
            }
            $this->assertDocumentLimits($exercises);

            $deleted = $deleteOriginals ? [$a->id, $b->id] : [];
            $merged = $this->log->execute($user, [
                'name' => $name ?? $a->name,
                'notes' => $notes ?? $this->notes($a->notes, $b->notes),
                'started_at' => ($a->started_at->lte($b->started_at) ? $a->started_at : $b->started_at)->toISOString(),
                'completed_at' => (($a->completed_at?->getTimestamp() ?? 0) >= ($b->completed_at?->getTimestamp() ?? 0) ? $a->completed_at : $b->completed_at)?->toISOString(),
                'routine_id' => $a->routine_id ?? $b->routine_id,
                'routine_name' => $a->routine_name ?? $b->routine_name,
                'client_id' => $clientId,
                'exercises' => $exercises,
                'replaces' => $deleted,
            ]);

            return ['workout' => $merged, 'conflicts' => $conflicts, 'deleted' => $deleted];
        });
    }

    /**
     * Comprueba los mismos límites estructurales que la edición directa antes de guardar o borrar.
     *
     * @param  list<array{exercise_id: string, notes: string|null, sets: list<array<string, mixed>>}>  $exercises
     */
    private function assertDocumentLimits(array $exercises): void
    {
        $maxExercises = min(32767, (int) config('zenith.max_exercises_per_workout'));
        if (count($exercises) > $maxExercises) {
            $message = "El entrenamiento fusionado supera el límite de {$maxExercises} ejercicios por entrenamiento.";
            throw new ZenithException($message, 422, ['exercises' => [$message]]);
        }
        $maxSets = min(32767, (int) config('zenith.max_sets_per_exercise'));
        $maxDrops = min(32767, (int) config('zenith.max_drops_per_set'));
        foreach ($exercises as $ei => $exercise) {
            if (count($exercise['sets']) > $maxSets) {
                $message = "El entrenamiento fusionado supera el límite de {$maxSets} series por ejercicio.";
                throw new ZenithException($message, 422, ["exercises.{$ei}.sets" => [$message]]);
            }
            foreach ($exercise['sets'] as $si => $set) {
                $drops = $set['drops'] ?? [];
                if (is_array($drops) && count($drops) > $maxDrops) {
                    $message = "El entrenamiento fusionado supera el límite de {$maxDrops} descensos por serie.";
                    throw new ZenithException($message, 422, ["exercises.{$ei}.sets.{$si}.drops" => [$message]]);
                }
            }
        }
    }

    /** @return array{0: list<array{exercise_id: string, notes: string|null, sets: list<array<string, mixed>>}>, 1: int} */
    private function exercises(Workout $a, Workout $b): array
    {
        $groups = [];
        foreach (['a' => $a, 'b' => $b] as $side => $workout) {
            foreach ($workout->exercises->sortBy('position') as $exercise) {
                $payload = $exercise->payload();
                if ($payload['exercise_id'] === null) {
                    throw new ZenithException('Un ejercicio ya no existe en el catálogo ('.$payload['name'].'); corrígelo antes de fusionar.', 422);
                }
                $key = (string) $payload['exercise_id'];
                $groups[$key] ??= ['exercise_id' => $key, 'notes' => [], 'a' => [], 'b' => []];
                $groups[$key][$side] = [...$groups[$key][$side], ...$payload['sets']];
                if (is_string($payload['notes']) && $payload['notes'] !== '') {
                    $groups[$key]['notes'][] = $payload['notes'];
                }
            }
        }

        $conflicts = 0;
        $result = [];
        foreach ($groups as $group) {
            $setsA = $this->effective($group['a']);
            $setsB = $this->effective($group['b']);
            $sets = [];
            for ($i = 0; $i < max(count($setsA), count($setsB)); $i++) {
                [$set, $conflict] = $this->choose($setsA[$i] ?? null, $setsB[$i] ?? null);
                $conflicts += $conflict ? 1 : 0;
                $sets[] = $this->clean($set);
            }
            if ($sets !== []) {
                $notes = implode("\n", array_unique($group['notes']));
                $result[] = ['exercise_id' => $group['exercise_id'], 'notes' => $notes === '' ? null : mb_substr($notes, 0, 1000), 'sets' => $sets];
            }
        }

        return [$result, $conflicts];
    }

    /**
     * Las series con peso o repeticiones; si no hay ninguna, todas.
     *
     * @param  list<array<string, mixed>>  $sets
     * @return list<array<string, mixed>>
     */
    private function effective(array $sets): array
    {
        $filled = array_values(array_filter($sets, fn (array $set): bool => ($set['weight_kg'] ?? 0) > 0 || ($set['reps'] ?? 0) > 0));

        return $filled === [] ? $sets : $filled;
    }

    /**
     * @param  array<string, mixed>|null  $a
     * @param  array<string, mixed>|null  $b
     * @return array{0: array<string, mixed>, 1: bool}
     */
    private function choose(?array $a, ?array $b): array
    {
        if ($a === null || $b === null) {
            return [$a ?? $b ?? [], false];
        }
        $volumeA = $this->volume($a);
        $volumeB = $this->volume($b);
        if ($volumeA > 0 && $volumeB <= 0) {
            return [$a, false];
        }
        if ($volumeB > 0 && $volumeA <= 0) {
            return [$b, false];
        }
        if ($this->clean($a) === $this->clean($b) || ($volumeA <= 0 && $volumeB <= 0)) {
            return [$a, false];
        }

        return [$volumeA >= $volumeB ? $a : $b, true];
    }

    /** @param array<string, mixed> $set */
    private function volume(array $set): float
    {
        $volume = (float) ($set['weight_kg'] ?? 0) * (int) ($set['reps'] ?? 0);
        foreach ($set['drops'] ?? [] as $drop) {
            $volume += (float) ($drop['weight_kg'] ?? 0) * (int) ($drop['reps'] ?? 0);
        }

        return $volume;
    }

    /**
     * Serie sin identificadores ni posiciones, lista para guardarse en el fusionado.
     *
     * @param  array<string, mixed>  $set
     * @return array<string, mixed>
     */
    private function clean(array $set): array
    {
        $values = fn (array $item): array => array_intersect_key($item, array_flip(['weight_kg', 'reps', 'rpe', 'target_rpe']));

        return [
            'set_type' => $set['set_type'] ?? 'R', 'set_kind' => $set['set_kind'] ?? 'normal', 'completed_at' => $set['completed_at'] ?? null,
            ...$values($set),
            'drops' => array_map($values, $set['drops'] ?? []),
        ];
    }

    private function notes(?string $a, ?string $b): ?string
    {
        $parts = array_values(array_unique(array_filter([trim((string) $a), trim((string) $b)], fn (string $part): bool => $part !== '')));

        return $parts === [] ? null : mb_substr(implode("\n\n", $parts), 0, self::MAX_NOTES);
    }
}
