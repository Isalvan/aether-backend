<?php

namespace Flowt\Mail\Http;

use Carbon\CarbonImmutable;
use Closure;

class MailInput
{
    /** @return array<string, mixed> */
    public static function approvalRules(): array
    {
        return [
            'movements' => ['required', 'array', 'list', 'min:1', 'max:20'],
            'movements.*' => ['required', 'array:kind,concept,amount_minor,currency,occurred_at,wallet_id,category_id,cash_withdrawal'],
            'movements.*.kind' => ['required', 'string', 'in:income,expense'],
            'movements.*.concept' => ['required', 'string', 'max:100', 'not_regex:/[\p{Cc}\p{Cf}]/u'],
            'movements.*.amount_minor' => ['required', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_int($value) || $value < 1 || $value >= 10_000_000) {
                    $fail('El importe debe ser un entero JSON positivo menor de 100000,00 en unidades mínimas.');
                }
            }],
            'movements.*.currency' => ['required', 'string', 'in:EUR'],
            'movements.*.occurred_at' => ['required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D', $value) !== 1) {
                    $fail('La fecha debe ser ISO 8601 con zona horaria.');

                    return;
                }
                $date = date_parse($value);
                if ($date['error_count'] > 0 || $date['warning_count'] > 0 || $date['year'] < 1900
                    || CarbonImmutable::parse($value)->utc()->greaterThan(CarbonImmutable::now('UTC')->addDay())) {
                    $fail('La fecha no es válida o supera un día futuro.');
                }
            }],
            'movements.*.wallet_id' => ['sometimes', 'nullable', 'uuid'],
            'movements.*.category_id' => ['sometimes', 'nullable', 'uuid'],
            'movements.*.cash_withdrawal' => ['sometimes', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_bool($value)) {
                    $fail('Indica si es un reintegro con un booleano JSON.');
                }
            }],
            'user_id' => ['missing'], 'status' => ['missing'], 'transaction_ids' => ['missing'],
        ];
    }
}
