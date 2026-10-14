<?php

namespace Zenith\Imports\Collections;

use Zenith\Imports\ImportContext;
use Zenith\Imports\Models\ImportMapping;
use Zenith\Routines\Actions\SaveRoutineDocument;
use Zenith\Routines\Models\Routine;

class RoutinesImporter
{
    public function __construct(private ExercisesImporter $exercises, private SaveRoutineDocument $save) {}

    /** @param array<string, mixed> $document */
    public function import(ImportContext $context, array $document): void
    {
        $id = $document['id'];
        $name = $context->text($document['name'] ?? null, 160, $id, 'routine.name');
        if ($name === null || trim($name) === '') {
            $context->report->omit('routines', $id, 'nombre ausente');

            return;
        }
        $mapping = $context->mapping('routines', $id);
        $target = $mapping === null ? null : Routine::withTrashed()->where('user_id', $context->user->id)->find($mapping->target_id);
        if (($target === null || $target->trashed()) && Routine::query()->where('user_id', $context->user->id)->count() >= (int) config('zenith.max_routines')) {
            $context->report->omit('routines', $id, 'límite de rutinas');

            return;
        }
        $slots = [];
        foreach ($context->rows($document['exercises'] ?? null, (int) config('zenith.max_slots_per_routine'), $id, 'routine.exercises') as $source) {
            $main = $source;
            if (isset($source['mainExerciseId'])) {
                $main = ['id' => $source['mainExerciseId'], 'name' => $source['mainName'] ?? $source['name'] ?? null,
                    'muscle' => $source['mainMuscle'] ?? $source['muscle'] ?? null, 'type' => $source['mainType'] ?? $source['type'] ?? null];
            }
            $options = [];
            $alternatives = $source['alternatives'] ?? [];
            if (! is_array($alternatives) || ! array_is_list($alternatives)) {
                $context->report->issue('alternativas inválidas', $id, true);
                $alternatives = [];
            }
            foreach ([$main, ...$alternatives] as $reference) {
                if (! is_string($reference) && ! is_array($reference)) {
                    $context->report->issue('alternativa inválida', $id, true);

                    continue;
                }
                if (count($options) >= min(5, (int) config('zenith.max_options_per_slot'))) {
                    $context->report->issue('límite de opciones de rutina', $id, true);

                    continue;
                }
                $exercise = $this->exercises->resolve($context, $reference, $id);
                if ($exercise === null) {
                    continue;
                }
                if (in_array($exercise->id, $options, true)) {
                    $context->report->issue('opción de rutina repetida', $id, true);

                    continue;
                }
                $options[] = $exercise->id;
            }
            if ($options === []) {
                $context->report->issue('hueco de rutina sin opciones', $id, true);

                continue;
            }
            $sets = [];
            foreach ($context->rows($source['sets'] ?? null, (int) config('zenith.max_sets_per_slot'), $id, 'routine.sets') as $set) {
                [$type, $kind] = self::kind($context, $set, $id);
                $drops = $set['drops'] ?? [];
                if (! is_array($drops) || ! array_is_list($drops)) {
                    $context->report->issue('lista inválida: routine.drops', $id, true);
                    $drops = [];
                }
                $planned = min(count($drops), 14, (int) config('zenith.max_drops_per_set'));
                for ($discarded = $planned; $discarded < count($drops); $discarded++) {
                    $context->report->issue('límite: routine.drops', $id, true);
                }
                if ($kind === 'normal' && $drops !== []) {
                    $context->report->issue('descensos de serie planificada normal descartados', $id, true);
                }
                $sets[] = ['set_type' => $type, 'set_kind' => $kind, 'planned_drops' => $kind === 'dropset' ? $planned : 0,
                    'target_weight_kg' => $context->weight($set['weight'] ?? null, 0, 99999.99, $id),
                    'target_reps' => $context->integer($set['reps'] ?? null, 1, 32767, $id, 'routine.reps'),
                    'target_rpe' => $context->number($set['targetRpe'] ?? $set['rpe'] ?? null, 1, 10, 1, $id, 'routine.rpe'),
                    'rest_seconds' => $context->integer($set['restSeconds'] ?? $set['rest'] ?? null, 0, 3600, $id, 'routine.rest')];
            }
            $slots[] = ['options' => $options, 'sets' => $sets, 'notes' => $context->text($source['notes'] ?? null, 1000, $id, 'routine.slot.notes')];
        }
        $data = ['name' => trim($name), 'notes' => $context->text($document['notes'] ?? null, 2000, $id, 'routine.notes'), 'slots' => $slots];
        $context->routines[$id] = $context->sync('routines', $id, ['source' => $document, 'resolved' => $data], function (?ImportMapping $mapping) use ($context, $target, $data): Routine {
            $routine = $target ?? new Routine;
            $replacing = $routine->exists;
            $routine->user_id = $context->user->id;
            $routine->name = $data['name'];
            $routine->is_active = true;
            $routine->setAttribute('deleted_at', null);
            $routine->save();

            return $this->save->importDocument($routine, $data, $replacing);
        }, $target !== null && ! $target->trashed() && $target->is_active);
    }

    /** @param array<string, mixed> $set
     * @return array{string, string}
     */
    public static function kind(ImportContext $context, array $set, string $id): array
    {
        $type = $set['setType'] ?? 'R';
        $kind = $set['setKind'] ?? 'normal';
        if (! in_array($type, ['W', 'R', 'F'], true)) {
            $context->report->issue('tipo de serie desconocido', $id);
            $type = 'R';
        }
        if (! in_array($kind, ['normal', 'dropset'], true)) {
            $context->report->issue('clase de serie desconocida', $id);
            $kind = 'normal';
        }
        if ($kind === 'dropset' && $type === 'W') {
            $context->report->issue('dropset de calentamiento convertida a trabajo', $id);
            $type = 'R';
        }

        return [$type, $kind];
    }
}
