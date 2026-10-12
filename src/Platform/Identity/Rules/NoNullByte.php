<?php

namespace Platform\Identity\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class NoNullByte implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && str_contains($value, "\0")) {
            $fail('La contraseña no puede contener bytes nulos.');
        }
    }
}
