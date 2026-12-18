<?php

namespace Zenith\Workouts\Http;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Zenith\Shared\Http\Validation;
use Zenith\Shared\Support\ClientKey;

class ValidateWorkoutDocument
{
    /** @return list<mixed> */
    public static function timestamp(bool $required = false): array
    {
        return [$required ? 'required' : 'sometimes', 'date', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/'];
    }

    /** Identificador del cliente para que reintentar un registro no duplique la sesión.
     * @return list<string>
     */
    public static function clientId(): array
    {
        return ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9_-]{1,128}$/'];
    }

    /** @return array<string, mixed> */
    public function execute(Request $request, bool $replacing): array
    {
        foreach (['name', 'routine_name'] as $field) {
            if (is_string($request->input($field))) {
                $request->merge([$field => trim($request->input($field))]);
            }
        }
        $rules = [
            'name' => ['required', 'string', 'min:1', 'max:200'],
            'routine_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'started_at' => self::timestamp(! $replacing),
            'exercises' => ['present', 'array', 'list', 'max:'.min(32767, (int) config('zenith.max_exercises_per_workout'))],
            'exercises.*' => ['required', 'array'],
            'exercises.*.id' => ['sometimes', 'uuid'],
            'exercises.*.exercise_id' => ['required', 'uuid'],
            'exercises.*.notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'exercises.*.sets' => ['present', 'array', 'list', 'max:'.min(32767, (int) config('zenith.max_sets_per_exercise'))],
            'exercises.*.sets.*' => ['present', 'array'],
            'exercises.*.sets.*.id' => ['sometimes', 'uuid'],
            'exercises.*.sets.*.set_type' => ['required', 'string', 'in:W,R,F'],
            'exercises.*.sets.*.set_kind' => ['required', 'string', 'in:normal,dropset'],
            'exercises.*.sets.*.completed_at' => ['nullable', ...self::timestamp()],
            'exercises.*.sets.*.drops' => ['sometimes', 'array', 'list', 'max:'.min(32767, (int) config('zenith.max_drops_per_set'))],
            'exercises.*.sets.*.drops.*' => ['present', 'array'],
            'exercises.*.sets.*.drops.*.id' => ['sometimes', 'uuid'],
        ];
        foreach (['exercises.*.sets.*', 'exercises.*.sets.*.drops.*'] as $prefix) {
            $rules[$prefix.'.weight_kg'] = ['sometimes', 'nullable', Validation::number(2, 0, 9999.99)];
            $rules[$prefix.'.reps'] = ['sometimes', 'nullable', Validation::integer(), 'integer', 'min:0', 'max:1000'];
            foreach (['rpe', 'target_rpe'] as $field) {
                $rules[$prefix.'.'.$field] = ['sometimes', 'nullable', Validation::number(1, 0, 10)];
            }
        }
        if ($replacing) {
            $rules['version'] = ['required', Validation::integer(), 'integer', 'min:1'];
            // Solo cambia el fin de una sesión ya terminada; una en curso se termina con /complete.
            $rules['completed_at'] = self::timestamp();
        } else {
            $rules['completed_at'] = self::timestamp(true);
            $rules['routine_id'] = ['sometimes', 'nullable', 'uuid'];
            $rules['client_id'] = self::clientId();
            // Id generado en la app: la sesión tiene el mismo id en el dispositivo y en el backend.
            $rules['id'] = ClientKey::rule();
            // Fusión de la aplicación: los entrenos sustituidos se borran en la misma transacción.
            // Admite UUID sueltos (clientes actuales) u objetos {id, version} para comprobar concurrencia.
            $seenReplaces = [];
            $rules['replaces'] = ['sometimes', 'array', 'list', 'max:10'];
            $rules['replaces.*'] = ['bail', 'required', static function (string $attribute, mixed $value, Closure $fail) use (&$seenReplaces): void {
                if (is_string($value)) {
                    if (! Str::isUuid($value)) {
                        $fail('El campo :attribute debe ser un UUID válido.');

                        return;
                    }
                    $id = strtolower($value);
                } elseif (is_array($value) && ! array_is_list($value)) {
                    $idValue = $value['id'] ?? null;
                    $version = $value['version'] ?? null;
                    if (! is_string($idValue) || ! Str::isUuid($idValue)) {
                        $fail('El campo :attribute debe indicar un UUID válido en id.');

                        return;
                    }
                    if (! is_int($version) || $version < 1) {
                        $fail('El campo :attribute debe indicar una versión entera positiva en version.');

                        return;
                    }
                    $id = strtolower($idValue);
                } else {
                    $fail('El campo :attribute debe ser un UUID o un objeto con id y version.');

                    return;
                }
                if (isset($seenReplaces[$id])) {
                    $fail('El campo :attribute no puede repetirse.');

                    return;
                }
                $seenReplaces[$id] = true;
            }];
        }
        $data = $request->validate($rules, [...Validation::messages(), 'date' => 'El campo :attribute debe ser una fecha-hora ISO 8601 válida.']);
        if (isset($data['replaces'])) {
            $data['replaces'] = array_map(static fn (mixed $item): array => is_array($item)
                ? ['id' => strtolower((string) $item['id']), 'version' => (int) $item['version']]
                : ['id' => strtolower((string) $item), 'version' => null], $data['replaces']);
        }
        $data['exercises'] ??= [];
        foreach ($data['exercises'] as $ei => &$exercise) {
            foreach (['id', 'exercise_id'] as $field) {
                if (isset($exercise[$field])) {
                    $exercise[$field] = strtolower($exercise[$field]);
                }
            }
            $exercise['sets'] ??= [];
            foreach ($exercise['sets'] as $si => &$set) {
                if (isset($set['id'])) {
                    $set['id'] = strtolower($set['id']);
                }
                $set['drops'] ??= [];
                // Like routine series, empty drop objects can be omitted by validated().
                $sent = $request->input("exercises.{$ei}.sets.{$si}.drops");
                foreach (is_array($sent) ? array_keys($sent) : [] as $di) {
                    $set['drops'][$di] ??= [];
                }
                ksort($set['drops']);
                $set['drops'] = array_values($set['drops']);
                foreach ($set['drops'] as &$drop) {
                    if (isset($drop['id'])) {
                        $drop['id'] = strtolower($drop['id']);
                    }
                }
                unset($drop);
            }
            unset($set);
        }
        unset($exercise);

        return $data;
    }
}
