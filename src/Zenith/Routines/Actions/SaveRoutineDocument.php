<?php

namespace Zenith\Routines\Actions;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Zenith\Exercises\Models\Exercise;
use Zenith\Routines\Models\Routine;
use Zenith\Routines\Models\RoutineSet;
use Zenith\Routines\Models\RoutineSlot;
use Zenith\Routines\Models\RoutineSlotOption;
use Zenith\Shared\Exceptions\ZenithException;

class SaveRoutineDocument
{
    /**
     * Caller holds the account and routine locks inside a transaction.
     *
     * @param  array<string, mixed>  $data
     */
    public function execute(Routine $routine, array $data, bool $replacing): Routine
    {
        return $this->write($routine, $data, $replacing, false);
    }

    /** Explicit import-only path permits archived exercises referenced by legacy documents.
     * Caller holds account and routine locks; HTTP availability checks remain unchanged.
     *
     * @param  array<string, mixed>  $data
     */
    public function importDocument(Routine $routine, array $data, bool $replacing): Routine
    {
        return $this->write($routine, $data, $replacing, true);
    }

    /** @param array<string, mixed> $entry
     * @return array<string, string|null>
     */
    private static function entry(array $entry): array
    {
        $result = [];
        foreach (['weight', 'reps', 'rpe', 'target_rpe'] as $field) {
            $result[$field] = isset($entry[$field]) && $entry[$field] !== '' ? $entry[$field] : null;
        }

        return $result;
    }

    /** @param array<string, mixed> $data */
    private function write(Routine $routine, array $data, bool $replacing, bool $importing): Routine
    {
        $routine->load(['slots.options', 'slots.sets']);
        $oldSlots = $routine->slots->keyBy('id');
        $oldSets = $routine->slots->flatMap(fn (RoutineSlot $slot) => $slot->sets)->keyBy('id');
        $exerciseIds = [];
        foreach ($data['slots'] as $slot) {
            array_push($exerciseIds, ...$slot['options']);
        }
        $exercises = Exercise::visibleTo($routine->user_id)->whereIn('id', array_unique($exerciseIds))->get()->keyBy('id');
        $seenSlots = [];
        $seenSets = [];
        foreach ($data['slots'] as $slotIndex => $slotData) {
            $slotId = $replacing ? ($slotData['id'] ?? null) : null;
            if ($slotId !== null && (! $oldSlots->has($slotId) || in_array($slotId, $seenSlots, true))) {
                throw ZenithException::invalid("slots.{$slotIndex}.id", 'El hueco no pertenece a esta rutina o está repetido.');
            }
            $seenSlots[] = $slotId;
            $oldSlot = $slotId === null ? null : $oldSlots->get($slotId);
            $seenExercises = [];
            foreach ($slotData['options'] as $optionIndex => $exerciseId) {
                $exercise = $exercises->get($exerciseId);
                if ($exercise === null || (! $importing && ! $exercise->is_active && ! ($oldSlot?->options->contains('exercise_id', $exerciseId) ?? false))) {
                    throw ZenithException::invalid("slots.{$slotIndex}.options.{$optionIndex}", 'El ejercicio no está disponible para este hueco.');
                }
                if (in_array($exerciseId, $seenExercises, true)) {
                    throw ZenithException::invalid("slots.{$slotIndex}.options.{$optionIndex}", 'Un ejercicio no puede repetirse en el mismo hueco.');
                }
                $seenExercises[] = $exerciseId;
            }
            foreach ($slotData['sets'] as $setIndex => $setData) {
                $setId = $replacing ? ($setData['id'] ?? null) : null;
                if ($setId !== null && (! $oldSets->has($setId) || in_array($setId, $seenSets, true))) {
                    throw ZenithException::invalid("slots.{$slotIndex}.sets.{$setIndex}.id", 'La serie no pertenece a esta rutina o está repetida.');
                }
                $seenSets[] = $setId;
                $kind = $setData['set_kind'] ?? 'normal';
                if ($kind === 'normal' && ($setData['planned_drops'] ?? 0) !== 0) {
                    throw ZenithException::invalid("slots.{$slotIndex}.sets.{$setIndex}.planned_drops", 'Solo una serie dropset puede tener descensos.');
                }
                if (isset($setData['drops'])) {
                    if ($kind !== 'dropset' && $setData['drops'] !== []) {
                        throw ZenithException::invalid("slots.{$slotIndex}.sets.{$setIndex}.drops", 'Solo una serie dropset puede tener descensos.');
                    }
                    if (isset($setData['planned_drops']) && $setData['planned_drops'] !== count($setData['drops'])) {
                        throw ZenithException::invalid("slots.{$slotIndex}.sets.{$setIndex}.planned_drops", 'planned_drops debe coincidir con el número de descensos.');
                    }
                }
                if ($kind === 'dropset' && ($setData['set_type'] ?? 'R') === 'W') {
                    throw ZenithException::invalid("slots.{$slotIndex}.sets.{$setIndex}.set_type", 'Una dropset no puede ser de calentamiento.');
                }
            }
        }

        // Negative positions are outside every final array position and fit smallint.
        DB::table('zenith_routine_slots')->where('routine_id', $routine->id)->update(['position' => DB::raw('-position - 1')]);
        if ($oldSlots->isNotEmpty()) {
            DB::table('zenith_routine_sets')->whereIn('routine_slot_id', $oldSlots->keys()->all())->update(['position' => DB::raw('-position - 1')]);
        }
        // Eloquent must see the temporary value as original, including unchanged final positions.
        foreach ($oldSlots as $oldSlot) {
            $oldSlot->position = -$oldSlot->position - 1;
            $oldSlot->syncOriginalAttribute('position');
        }
        foreach ($oldSets as $oldSet) {
            $oldSet->position = -$oldSet->position - 1;
            $oldSet->syncOriginalAttribute('position');
        }
        $retainedSlots = [];
        $retainedSets = [];
        foreach ($data['slots'] as $slotIndex => $slotData) {
            $slotId = $replacing ? ($slotData['id'] ?? null) : null;
            $slot = $slotId === null ? new RoutineSlot : $oldSlots->get($slotId);
            $slot->routine_id = $routine->id;
            $slot->position = $slotIndex;
            $slot->notes = $slotData['notes'] ?? null;
            $slot->save();
            $retainedSlots[] = $slot->id;
            $slot->options()->delete();
            foreach ($slotData['options'] as $optionIndex => $exerciseId) {
                $option = new RoutineSlotOption;
                $option->routine_slot_id = $slot->id;
                $option->exercise_id = $exerciseId;
                $option->position = $optionIndex;
                $option->save();
            }
            foreach ($slotData['sets'] as $setIndex => $setData) {
                $setId = $replacing ? ($setData['id'] ?? null) : null;
                $set = $setId === null ? new RoutineSet : $oldSets->get($setId);
                $set->fill([
                    'set_type' => 'R', 'set_kind' => 'normal', 'planned_drops' => 0,
                    'target_weight_kg' => null, 'target_reps' => null, 'target_rpe' => null, 'rest_seconds' => null, 'entry' => null, 'drops' => null,
                    ...Arr::only($setData, RoutineSet::FIELDS),
                ]);
                if (isset($setData['drops'])) {
                    $set->planned_drops = count($setData['drops']);
                    $set->drops = $setData['drops'] === [] ? null : array_map(self::entry(...), $setData['drops']);
                }
                $set->entry = isset($setData['entry']) ? self::entry($setData['entry']) : null;
                $set->routine_slot_id = $slot->id;
                $set->position = $setIndex;
                $set->save();
                $retainedSets[] = $set->id;
            }
        }
        if ($oldSets->isNotEmpty()) {
            RoutineSet::query()->whereIn('id', $oldSets->keys()->all())->whereNotIn('id', $retainedSets)->delete();
        }
        RoutineSlot::query()->where('routine_id', $routine->id)->whereNotIn('id', $retainedSlots)->delete();
        $routine->name = $data['name'];
        $routine->notes = $data['notes'] ?? null;
        $routine->rest = $data['rest'] ?? null;
        if ($replacing) {
            $routine->version++;
        }
        $routine->save();

        return $routine->load(['slots.options.exercise', 'slots.sets']);
    }
}
