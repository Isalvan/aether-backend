<?php

namespace Zenith\Routines\Http;

use Illuminate\Http\Request;
use Zenith\Shared\Http\Validation;
use Zenith\Shared\Support\ClientKey;
use Zenith\Workouts\Http\ValidateWorkoutDocument;

class ValidateRoutineDocument
{
    /** Valores tal como se escribieron en la aplicación: texto de hasta 20 caracteres o null.
     * @return array<string, list<mixed>>
     */
    private static function entryRules(string $prefix, bool $required = false): array
    {
        $rules = [$prefix => [$required ? 'present' : 'sometimes', ...($required ? [] : ['nullable']), 'array:weight,reps,rpe,target_rpe']];
        foreach (['weight', 'reps', 'rpe', 'target_rpe'] as $field) {
            $rules[$prefix.'.'.$field] = ['sometimes', 'nullable', 'string', 'max:20'];
        }

        return $rules;
    }

    /** @return array<string, mixed> */
    public function execute(Request $request, bool $replacing): array
    {
        if (is_string($request->input('name'))) {
            $request->merge(['name' => trim($request->input('name'))]);
        }
        $rules = [
            'name' => ['required', 'string', 'min:1', 'max:160'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'slots' => ['present', 'array', 'list', 'max:'.config('zenith.max_slots_per_routine')],
            'slots.*' => ['required', 'array'],
            'slots.*.notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'slots.*.options' => ['required', 'array', 'list', 'min:1', 'max:'.min(11, (int) config('zenith.max_options_per_slot'))],
            'slots.*.options.*' => ['required', 'uuid'],
            'slots.*.sets' => ['present', 'array', 'list', 'max:'.config('zenith.max_sets_per_slot')],
            'slots.*.sets.*' => ['present', 'array'],
            'slots.*.sets.*.set_type' => ['sometimes', 'string', 'in:W,R,F'],
            'slots.*.sets.*.set_kind' => ['sometimes', 'string', 'in:normal,dropset'],
            'slots.*.sets.*.planned_drops' => ['sometimes', Validation::integer(), 'integer', 'min:0', 'max:'.min(14, (int) config('zenith.max_drops_per_set'))],
            'slots.*.sets.*.target_weight_kg' => ['sometimes', 'nullable', Validation::number(2, 0, 99999.99)],
            'slots.*.sets.*.target_reps' => ['sometimes', 'nullable', Validation::integer(), 'integer', 'min:1', 'max:32767'],
            'slots.*.sets.*.target_rpe' => ['sometimes', 'nullable', Validation::number(1, 1, 10)],
            'slots.*.sets.*.rest_seconds' => ['sometimes', 'nullable', Validation::integer(), 'integer', 'min:0', 'max:3600'],
            ...self::entryRules('slots.*.sets.*.entry'),
            'slots.*.sets.*.drops' => ['sometimes', 'nullable', 'array', 'list', 'max:'.min(14, (int) config('zenith.max_drops_per_set'))],
            ...self::entryRules('slots.*.sets.*.drops.*', true),
            ...Validation::rest(),
        ];
        if (! $replacing) {
            // Id que pone la app al crear sin conexión: reintentar el alta no duplica la rutina.
            $rules['client_id'] = ValidateWorkoutDocument::clientId();
            // Id generado en la app: la rutina tiene el mismo id en el dispositivo y en el backend.
            $rules['id'] = ClientKey::rule();
        }
        if ($replacing) {
            $rules['version'] = ['required', Validation::integer(), 'integer'];
            $rules['slots.*.id'] = ['sometimes', 'uuid', 'distinct:strict'];
            $rules['slots.*.sets.*.id'] = ['sometimes', 'uuid', 'distinct:strict'];
        }

        $data = $request->validate($rules, Validation::messages());
        $data['slots'] ??= [];
        foreach ($data['slots'] as $slotIndex => &$slot) {
            $slot['sets'] ??= [];
            // Una serie enviada como objeto vacío es válida (todo por defecto), pero la validación la descarta.
            $sent = $request->input("slots.{$slotIndex}.sets");
            foreach (is_array($sent) ? array_keys($sent) : [] as $setIndex) {
                $slot['sets'][$setIndex] ??= [];
            }
            ksort($slot['sets']);
            $slot['sets'] = array_values($slot['sets']);
            foreach ($slot['sets'] as $setIndex => &$set) {
                // Igual que las series: un descenso enviado como objeto vacío es válido.
                $sentDrops = $request->input("slots.{$slotIndex}.sets.{$setIndex}.drops");
                if (is_array($sentDrops)) {
                    $drops = $set['drops'] ?? [];
                    foreach (array_keys($sentDrops) as $dropIndex) {
                        $drops[$dropIndex] ??= [];
                    }
                    ksort($drops);
                    $set['drops'] = array_values($drops);
                }
            }
            unset($set);
            $slot['options'] = array_map('strtolower', $slot['options']);
            if ($replacing && isset($slot['id'])) {
                $slot['id'] = strtolower($slot['id']);
            }
            if ($replacing) {
                foreach ($slot['sets'] as &$set) {
                    if (isset($set['id'])) {
                        $set['id'] = strtolower($set['id']);
                    }
                }
                unset($set);
            }
        }
        unset($slot);
        $data['rest'] = Validation::restValue($data['rest'] ?? null);

        return $data;
    }
}
