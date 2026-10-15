<?php

namespace Zenith\Imports\Collections;

use Zenith\Exercises\Models\Exercise;
use Zenith\Imports\ImportContext;
use Zenith\Imports\Models\ImportMapping;

class ExercisesImporter
{
    /** @param array<string, mixed> $document */
    public function import(ImportContext $context, array $document): void
    {
        $id = $document['id'];
        $snapshot = $this->snapshot($context, $document, $id);
        if ($snapshot === null) {
            $context->report->omit('custom_exercises', $id, 'instantánea ausente');

            return;
        }
        $mapping = $context->mapping('custom_exercises', $id);
        $target = $mapping === null ? null : Exercise::withTrashed()->where('owner_user_id', $context->user->id)->find($mapping->target_id);
        $protected = $mapping !== null && $target !== null && ($mapping->created_by_import === false
            || ImportMapping::query()->where('user_id', $context->user->id)->where('target_table', $target->getTable())
                ->where('target_id', $target->id)->where('id', '!=', $mapping->id)->whereNotNull('source_hash')->exists());
        $same = Exercise::query()->where('owner_user_id', $context->user->id)->where('normalized_name', Exercise::normalize($snapshot['name']))
            ->where('muscle_code', $snapshot['muscle_code'])->where('equipment_code', $snapshot['equipment_code'])->first();
        if (! $protected && $same !== null && $target !== null && $same->id !== $target->id) {
            $context->report->omit('custom_exercises', $id, 'colisión exacta con otro ejercicio propio');

            return;
        }
        $writableTarget = $protected ? null : $target;
        if (($writableTarget === null || $writableTarget->trashed()) && $same === null && Exercise::query()->where('owner_user_id', $context->user->id)->count() >= (int) config('zenith.max_custom_exercises')) {
            $context->report->omit('custom_exercises', $id, 'límite de ejercicios propios');

            return;
        }
        $targetId = $context->sync('custom_exercises', $id, $document, function (?ImportMapping $mapping) use ($context, $snapshot, $writableTarget, $same): Exercise {
            // Adopting an exact match never edits an exercise owned by another source or the API.
            if ($writableTarget === null && $same !== null) {
                return $same;
            }
            $exercise = $writableTarget ?? new Exercise;
            $exercise->owner_user_id = $context->user->id;
            $exercise->fill($snapshot);
            $exercise->normalized_name = Exercise::normalize($snapshot['name']);
            $exercise->is_active = true;
            $exercise->setAttribute('deleted_at', null);
            $exercise->save();

            return $exercise;
        }, $target !== null && ! $target->trashed() && ($protected || $target->is_active));
        $context->exercises[$id] = $targetId;
        if (is_string($document['exerciseId'] ?? null)) {
            $alias = $document['exerciseId'];
            if (array_key_exists($alias, $context->exerciseAliases) && $context->exerciseAliases[$alias] !== $targetId) {
                $context->report->issue('alias de ejercicio ambiguo', $id, true);
                $context->exerciseAliases[$alias] = null;
            } else {
                $context->exerciseAliases[$alias] = $targetId;
            }
        }
    }

    /** @param array<string, mixed> $source
     * @return array{name: string, muscle_code: string, equipment_code: string}|null
     */
    public function snapshot(ImportContext $context, array $source, string $id): ?array
    {
        if (! is_string($source['name'] ?? null) || trim($source['name']) === '' || ! is_string($source['muscle'] ?? null) || ! is_string($source['type'] ?? null)) {
            return null;
        }
        if (mb_strlen(trim($source['name'])) > 160) {
            $context->report->issue('nombre de ejercicio excede límite; no se recorta para resolver', $id, true);

            return null;
        }
        $name = $context->text(trim($source['name']), 160, $id, 'exercise.name');
        if ($name === null) {
            return null;
        }
        $muscle = $this->code($context, $source['muscle'], ['PECHO' => 'chest', 'ESPALDA' => 'back', 'PIERNAS' => 'legs', 'HOMBROS' => 'shoulders', 'BRAZOS' => 'arms', 'CORE' => 'core'], $id, 'músculo');
        $equipment = $this->code($context, $source['type'], ['BARRA' => 'barbell', 'MANCUERNA' => 'dumbbell', 'CABLE' => 'cable', 'MÁQUINA' => 'machine', 'MAQUINA' => 'machine', 'PESO CORPORAL' => 'bodyweight'], $id, 'equipamiento');

        return ['name' => $name, 'muscle_code' => $muscle, 'equipment_code' => $equipment];
    }

    /** Preserve each known historical field when an id resolves an incomplete snapshot.
     * @param  array<string, mixed>  $source
     * @return array{name: string, muscle_code: string, equipment_code: string}
     */
    public function historicalSnapshot(ImportContext $context, array $source, Exercise $exercise, string $id): array
    {
        $snapshot = $this->snapshot($context, $source, $id);
        if ($snapshot !== null) {
            return $snapshot;
        }
        $context->report->issue('instantánea incompleta completada desde ejercicio resuelto', $id);
        $name = $context->text($source['name'] ?? null, 160, $id, 'workout.exercise.name');
        $muscle = is_string($source['muscle'] ?? null)
            ? $this->code($context, $source['muscle'], ['PECHO' => 'chest', 'ESPALDA' => 'back', 'PIERNAS' => 'legs', 'HOMBROS' => 'shoulders', 'BRAZOS' => 'arms', 'CORE' => 'core'], $id, 'músculo') : $exercise->muscle_code;
        $equipment = is_string($source['type'] ?? null)
            ? $this->code($context, $source['type'], ['BARRA' => 'barbell', 'MANCUERNA' => 'dumbbell', 'CABLE' => 'cable', 'MÁQUINA' => 'machine', 'MAQUINA' => 'machine', 'PESO CORPORAL' => 'bodyweight'], $id, 'equipamiento') : $exercise->equipment_code;

        return ['name' => $name !== null && trim($name) !== '' ? trim($name) : $exercise->name, 'muscle_code' => $muscle, 'equipment_code' => $equipment];
    }

    /** @param array<string, string> $codes */
    private function code(ImportContext $context, string $value, array $codes, string $id, string $field): string
    {
        $code = $codes[mb_strtoupper(trim($value), 'UTF-8')] ?? null;
        if ($code === null) {
            $context->report->issue($field.' desconocido', $id);
        }

        return $code ?? 'other';
    }

    /** @param array<string, mixed>|string $reference */
    public function resolve(ImportContext $context, array|string $reference, string $id): ?Exercise
    {
        $source = is_string($reference) ? ['id' => $reference] : $reference;
        $sourceId = $source['exerciseId'] ?? $source['id'] ?? null;
        if (is_string($sourceId)) {
            $system = Exercise::query()->whereNull('owner_user_id')->where('system_key', $sourceId)->first();
            if ($system !== null) {
                return $system;
            }
            if (isset($context->exercises[$sourceId])) {
                return Exercise::query()->where('owner_user_id', $context->user->id)->find($context->exercises[$sourceId]);
            }
            if (isset($context->exerciseAliases[$sourceId])) {
                return Exercise::query()->where('owner_user_id', $context->user->id)->find($context->exerciseAliases[$sourceId]);
            }
        }
        $snapshot = $this->snapshot($context, $source, $id);
        if ($snapshot === null) {
            $context->report->issue('referencia sin ejercicio ni instantánea', $id, true);

            return null;
        }
        $matches = Exercise::visibleTo($context->user->id)->where('normalized_name', Exercise::normalize($snapshot['name']))
            ->where('muscle_code', $snapshot['muscle_code'])->where('equipment_code', $snapshot['equipment_code'])->orderByRaw('owner_user_id NULLS FIRST')->get();
        if ($matches->count() > 1) {
            $context->report->issue('coincidencia exacta múltiple; se usa catálogo del sistema', $id);
        }
        $combination = hash('sha256', json_encode([Exercise::normalize($snapshot['name']), $snapshot['muscle_code'], $snapshot['equipment_code']], JSON_THROW_ON_ERROR));
        $firstReference = ! in_array($combination, $context->seen['exercise_snapshots'] ?? [], true);
        $context->seen['exercise_snapshots'][] = $combination;
        if ($matches->isNotEmpty()) {
            if ($firstReference && $context->mapping('exercise_snapshots', $combination) !== null) {
                $context->report->count('exercise_snapshots', 'read');
                $context->report->count('exercise_snapshots', 'unchanged');
            }

            return $matches->first();
        }
        $mapping = $context->mapping('exercise_snapshots', $combination);
        $target = $mapping === null ? null : Exercise::withTrashed()->where('owner_user_id', $context->user->id)->find($mapping->target_id);
        if (($target === null || $target->trashed()) && Exercise::query()->where('owner_user_id', $context->user->id)->count() >= (int) config('zenith.max_custom_exercises')) {
            $context->report->issue('límite de ejercicios desde instantánea', $id, true);

            return null;
        }
        $context->report->count('exercise_snapshots', 'read');
        $targetId = $context->sync('exercise_snapshots', $combination, $snapshot, function (?ImportMapping $mapping) use ($context, $snapshot, $target): Exercise {
            $exercise = $target ?? new Exercise;
            $exercise->owner_user_id = $context->user->id;
            $exercise->fill($snapshot);
            $exercise->normalized_name = Exercise::normalize($snapshot['name']);
            $exercise->is_active = true;
            $exercise->setAttribute('deleted_at', null);
            $exercise->save();

            return $exercise;
        }, $target !== null && ! $target->trashed() && $target->is_active);
        $context->report->issue('ejercicio creado desde instantánea', $id);

        return Exercise::query()->where('owner_user_id', $context->user->id)->find($targetId);
    }
}
