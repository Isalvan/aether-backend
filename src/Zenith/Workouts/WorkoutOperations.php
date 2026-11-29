<?php

namespace Zenith\Workouts;

use InvalidArgumentException;

/**
 * Aplica cambios puntuales a un entrenamiento y devuelve el documento completo que espera la sustitución
 * (`PUT /workouts/{id}`). Las operaciones se aplican en orden sobre el resultado de la anterior, con índices
 * desde 0; si una no es válida no se aplica ninguna.
 */
class WorkoutOperations
{
    public const OPERATIONS = ['update_set', 'add_set', 'remove_set', 'add_exercise', 'remove_exercise', 'replace_exercise', 'move_exercise', 'update_exercise_notes'];

    private const SET_FIELDS = ['set_type', 'set_kind', 'weight_kg', 'reps', 'rpe', 'target_rpe', 'completed_at', 'drops'];

    /**
     * @param  array<string, mixed>  $workout  Entrenamiento tal como lo devuelve la API.
     * @param  array<mixed>  $operations
     * @return list<array<string, mixed>> Ejercicios del documento.
     */
    public static function apply(array $workout, array $operations): array
    {
        $exercises = array_map(fn (array $exercise): array => [
            'id' => $exercise['id'], 'exercise_id' => $exercise['exercise_id'], 'notes' => $exercise['notes'],
            'sets' => array_map(fn (array $set): array => self::set($set, true), $exercise['sets']),
        ], $workout['exercises'] ?? []);

        foreach (array_values($operations) as $n => $operation) {
            if (! is_array($operation) || ! in_array($operation['op'] ?? null, self::OPERATIONS, true)) {
                throw new InvalidArgumentException('Operación '.$n.': op debe ser una de '.implode(', ', self::OPERATIONS).'.');
            }
            $fail = fn (string $message) => throw new InvalidArgumentException('Operación '.$n.' ('.$operation['op'].'): '.$message);
            $index = function (string $field, int $count, bool $append = false) use ($operation, $fail): int {
                $value = $operation[$field] ?? null;
                if (! is_int($value) || $value < 0 || $value > ($append ? $count : $count - 1)) {
                    $fail($field.' debe ser un índice entre 0 y '.($append ? $count : $count - 1).'.');
                }

                return $value;
            };

            switch ($operation['op']) {
                case 'add_exercise':
                    if (! is_string($operation['exercise_id'] ?? null)) {
                        $fail('falta exercise_id.');
                    }
                    $position = isset($operation['position']) ? $index('position', count($exercises), true) : count($exercises);
                    array_splice($exercises, $position, 0, [[
                        'exercise_id' => $operation['exercise_id'], 'notes' => $operation['notes'] ?? null,
                        'sets' => array_map(fn (mixed $set): array => is_array($set) ? self::set($set) : $fail('cada serie debe ser un objeto.'), is_array($operation['sets'] ?? null) ? $operation['sets'] : []),
                    ]]);
                    break;
                case 'move_exercise':
                    $from = $index('from', count($exercises));
                    $to = $index('to', count($exercises));
                    $moved = array_splice($exercises, $from, 1);
                    array_splice($exercises, $to, 0, $moved);
                    break;
                default:
                    $e = $index('exercise_index', count($exercises));
                    $sets = $exercises[$e]['sets'];
                    switch ($operation['op']) {
                        case 'remove_exercise':
                            array_splice($exercises, $e, 1);
                            break 2;
                        case 'replace_exercise':
                            if (! is_string($operation['exercise_id'] ?? null)) {
                                $fail('falta exercise_id.');
                            }
                            // Ejercicio nuevo con las mismas series, sin los identificadores del anterior.
                            $exercises[$e] = ['exercise_id' => $operation['exercise_id'], 'notes' => $exercises[$e]['notes'],
                                'sets' => array_map(fn (array $set): array => self::withoutIds($set), $sets)];
                            break 2;
                        case 'update_exercise_notes':
                            $exercises[$e]['notes'] = $operation['notes'] ?? null;
                            break 2;
                        case 'add_set':
                            if (! is_array($operation['set'] ?? null)) {
                                $fail('falta set.');
                            }
                            $position = isset($operation['position']) ? $index('position', count($sets), true) : count($sets);
                            array_splice($sets, $position, 0, [self::set($operation['set'])]);
                            break;
                        case 'remove_set':
                            array_splice($sets, $index('set_index', count($sets)), 1);
                            break;
                        case 'update_set':
                            $s = $index('set_index', count($sets));
                            $sets[$s] = [...$sets[$s], ...self::changes($operation)];
                            break;
                    }
                    $exercises[$e]['sets'] = $sets;
            }
        }

        return array_values($exercises);
    }

    /**
     * @param  array<string, mixed>  $set
     * @return array<string, mixed>
     */
    private static function set(array $set, bool $keepIds = false): array
    {
        $result = array_intersect_key($set, array_flip([...self::SET_FIELDS, ...($keepIds ? ['id'] : [])]));
        $result['set_type'] ??= 'R';
        $result['set_kind'] ??= 'normal';
        $result['drops'] = array_map(fn (mixed $drop): array => array_intersect_key(is_array($drop) ? $drop : [], array_flip([...($keepIds ? ['id'] : []), 'weight_kg', 'reps', 'rpe', 'target_rpe'])), $result['drops'] ?? []);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $set
     * @return array<string, mixed>
     */
    private static function withoutIds(array $set): array
    {
        unset($set['id']);
        $set['drops'] = array_map(function (array $drop): array {
            unset($drop['id']);

            return $drop;
        }, $set['drops'] ?? []);

        return $set;
    }

    /**
     * @param  array<string, mixed>  $operation
     * @return array<string, mixed>
     */
    private static function changes(array $operation): array
    {
        return array_intersect_key($operation, array_flip(self::SET_FIELDS));
    }
}
