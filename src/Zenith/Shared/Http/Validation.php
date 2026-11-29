<?php

namespace Zenith\Shared\Http;

use Closure;

class Validation
{
    /** Descanso por tipo de serie: {"W": s, "R": s, "F": s}, de 15 a 600 segundos, como en la aplicación original.
     * @return array<string, list<mixed>>
     */
    public static function rest(string $prefix = 'rest'): array
    {
        $rules = [$prefix => ['sometimes', 'nullable', 'array:W,R,F']];
        foreach (['W', 'R', 'F'] as $type) {
            $rules[$prefix.'.'.$type] = ['sometimes', 'nullable', self::integer(), 'integer', 'min:15', 'max:600'];
        }

        return $rules;
    }

    /** Normaliza `rest`: sin claves nulas y null si queda vacío.
     * @return array<string, int>|null
     */
    public static function restValue(mixed $rest): ?array
    {
        if (! is_array($rest)) {
            return null;
        }
        $result = [];
        foreach (['W', 'R', 'F'] as $type) {
            if (isset($rest[$type])) {
                $result[$type] = (int) $rest[$type];
            }
        }

        return $result === [] ? null : $result;
    }

    public static function number(int $decimals, float $min, float $max, bool $exclusiveMin = false): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($decimals, $min, $max, $exclusiveMin): void {
            if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value) || $value != round($value, $decimals)) {
                $fail("El campo :attribute debe ser un número JSON con un máximo de {$decimals} decimales.");

                return;
            }
            if ($value > $max || ($exclusiveMin ? $value <= $min : $value < $min)) {
                $fail('El campo :attribute está fuera del intervalo permitido.');
            }
        };
    }

    public static function integer(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_int($value)) {
                $fail('El campo :attribute debe ser un número entero JSON.');
            }
        };
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'required' => 'El campo :attribute es obligatorio.',
            'present' => 'El campo :attribute debe estar presente.',
            'string' => 'El campo :attribute debe ser un texto.',
            'array' => 'El campo :attribute debe ser una lista.',
            'list' => 'El campo :attribute debe ser una lista ordenada.',
            'integer' => 'El campo :attribute debe ser un número entero.',
            'boolean' => 'El campo :attribute debe ser un booleano.',
            'min' => 'El campo :attribute debe tener un mínimo de :min.',
            'max' => 'El campo :attribute no puede superar :max.',
            'in' => 'El valor de :attribute no es válido.',
            'distinct' => 'El campo :attribute no puede repetirse.',
            'uuid' => 'El campo :attribute debe ser un UUID válido.',
            'date_format' => 'El formato de :attribute no es válido.',
            'before' => 'La fecha :attribute debe ser anterior a :date.',
            'after_or_equal' => 'La fecha :attribute no puede ser anterior a :date.',
            'before_or_equal' => 'La fecha :attribute no puede ser posterior a :date.',
            'regex' => 'El formato de :attribute no es válido.',
        ];
    }
}
