<?php

namespace Flowt\Banks\Http;

use Closure;
use Illuminate\Http\Request;

class BankInput
{
    /** @return list<string> */
    public static function nameRules(Request $request): array
    {
        $name = $request->input('name');
        if (is_string($name)) {
            $request->merge(['name' => trim(preg_replace('/\s+/u', ' ', $name) ?? $name)]);
        }

        return ['required', 'string', 'min:1', 'max:40'];
    }

    public static function integer(?int $minimum = null, ?int $maximum = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($minimum, $maximum): void {
            if (! is_int($value) || ($minimum !== null && $value < $minimum) || ($maximum !== null && $value > $maximum)) {
                $fail('El valor debe ser un número JSON entero dentro del rango admitido.');
            }
        };
    }
}
