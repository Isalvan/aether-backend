<?php

namespace Platform\Applications\Http\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use stdClass;

class PublicConfiguration implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof stdClass) {
            $fail('La configuración pública debe ser un objeto JSON.');

            return;
        }

        $serialized = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($serialized === false || strlen($serialized) > 8192) {
            $fail('La configuración pública no puede superar 8 KB serializada.');

            return;
        }

        if ($this->containsSensitiveKey($value)) {
            $fail('La configuración pública no puede contener claves de secretos.');
        }
    }

    private function containsSensitiveKey(mixed $value): bool
    {
        if (! is_object($value) && ! is_array($value)) {
            return false;
        }

        foreach ($value as $key => $child) {
            if (preg_match('/password|token|secret|private[\s_-]*key|key[\s_-]*private|clave[\s_-]*privada/i', (string) $key) === 1
                || $this->containsSensitiveKey($child)) {
                return true;
            }
        }

        return false;
    }
}
