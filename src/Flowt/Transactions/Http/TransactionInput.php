<?php

namespace Flowt\Transactions\Http;

use Carbon\CarbonImmutable;
use Closure;
use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\TaxKind;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TransactionInput
{
    /** @return array<string, mixed> */
    public static function storeRules(Request $request): array
    {
        $transfer = $request->input('kind') === Transaction::KIND_TRANSFER;
        $hasWallet = array_key_exists('wallet_id', $request->all());
        $hasEntries = array_key_exists('entries', $request->all());

        return [
            ...self::editableRules($request),
            'concept' => ['required', ...self::conceptRules($request)],
            'kind' => ['required', 'string', 'in:income,expense,transfer'],
            'amount_minor' => ['required', self::amount()],
            'category_id' => $transfer ? ['missing'] : ['sometimes', 'nullable', 'uuid'],
            'is_internal' => $transfer ? ['missing'] : ['sometimes', 'boolean'],
            // Sin wallet_id ni entries el movimiento se asigna solo (ver AllocateAutomatically).
            'wallet_id' => $transfer || $hasEntries ? ['missing'] : ['sometimes', 'required', 'uuid'],
            'entries' => $transfer || $hasWallet ? ['missing'] : ['sometimes', 'required', 'array', 'min:1', 'max:20', 'list'],
            'entries.*' => ['required', 'array:wallet_id,amount_minor'],
            'entries.*.wallet_id' => ['required', 'uuid', 'distinct:ignore_case'],
            'entries.*.amount_minor' => ['required', self::amount()],
            'from_wallet_id' => $transfer ? ['required', 'uuid'] : ['missing'],
            'to_wallet_id' => $transfer ? ['required', 'uuid', function (string $attribute, mixed $value, Closure $fail) use ($request): void {
                $from = $request->input('from_wallet_id');
                if (is_string($value) && is_string($from) && strtolower($value) === strtolower($from)) {
                    $fail('Las carteras de origen y destino deben ser distintas.');
                }
            }] : ['missing'],
            'currency' => ['missing'], 'source' => ['missing'], 'status' => ['missing'], 'user_id' => ['missing'],
        ];
    }

    /** @return array<string, mixed> */
    public static function updateRules(Request $request): array
    {
        $rules = [
            ...self::editableRules($request),
            'tax_kind' => ['sometimes', 'nullable', 'string', Rule::in([...TaxKind::values(), TaxKind::NONE])],
            'is_internal' => ['sometimes', 'boolean'],
            'amount_minor' => ['missing'], 'kind' => ['missing'], 'entries' => ['missing'],
            'wallet_id' => ['missing'], 'from_wallet_id' => ['missing'], 'to_wallet_id' => ['missing'],
            'currency' => ['missing'], 'source' => ['missing'], 'status' => ['missing'], 'user_id' => ['missing'],
            'voided_at' => ['missing'], 'posted_at' => ['missing'],
        ];
        foreach (array_keys($request->all()) as $field) {
            if (! array_key_exists($field, $rules)) {
                $rules[str_replace('.', '\\.', $field)] = ['missing'];
            }
        }

        return $rules;
    }

    /** @return array<string, mixed> */
    private static function editableRules(Request $request): array
    {
        return [
            'concept' => ['sometimes', 'required', ...self::conceptRules($request)],
            'subscription_id' => ['sometimes', 'nullable', 'uuid'],
            'financial_account_id' => ['sometimes', 'nullable', 'uuid'],
            'category_id' => ['sometimes', 'nullable', 'uuid'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'occurred_at' => ['sometimes', 'required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value)
                    || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D', $value) !== 1) {
                    $fail('La fecha debe ser ISO 8601 e incluir la zona horaria.');

                    return;
                }
                $parsed = date_parse($value);
                if ($parsed['error_count'] > 0 || $parsed['warning_count'] > 0) {
                    $fail('La fecha no es válida.');

                    return;
                }
                if (CarbonImmutable::parse($value)->utc()->greaterThan(CarbonImmutable::now('UTC')->addDay())) {
                    $fail('La fecha no puede superar un día en el futuro.');
                }
            }],
        ];
    }

    private static function amount(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_int($value) || $value < 1 || $value > (int) config('flowt.max_amount_minor')) {
                $fail('El importe debe ser un número JSON entero entre 1 y '.config('flowt.max_amount_minor').'.');
            }
        };
    }

    /** @return list<string|Closure> */
    private static function conceptRules(Request $request): array
    {
        // TrimStrings elimina controles periféricos: comprobar también el texto JSON original.
        $original = $request->isJson() ? json_decode((string) $request->getContent(), true) : null;

        return ['string', 'min:1', 'max:500', 'not_regex:/[\p{Cc}\p{Cf}]/u',
            function (string $attribute, mixed $value, Closure $fail) use ($original): void {
                if (is_array($original) && isset($original['concept']) && is_string($original['concept'])
                    && preg_match('/[\p{Cc}\p{Cf}]/u', $original['concept']) === 1) {
                    $fail('El concepto no puede contener caracteres de control ni saltos de línea.');
                }
            },
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array{wallet_id: string, amount_minor: int, wallet_field: string}>|null Null si hay que asignar las carteras automáticamente.
     */
    public static function signedEntries(array $data): ?array
    {
        if ($data['kind'] === Transaction::KIND_TRANSFER) {
            return [
                ['wallet_id' => $data['from_wallet_id'], 'amount_minor' => -$data['amount_minor'], 'wallet_field' => 'from_wallet_id'],
                ['wallet_id' => $data['to_wallet_id'], 'amount_minor' => $data['amount_minor'], 'wallet_field' => 'to_wallet_id'],
            ];
        }

        $sign = $data['kind'] === Transaction::KIND_EXPENSE ? -1 : 1;
        if (isset($data['wallet_id'])) {
            return [['wallet_id' => $data['wallet_id'], 'amount_minor' => $sign * $data['amount_minor'], 'wallet_field' => 'wallet_id']];
        }

        if (! isset($data['entries'])) {
            return null;
        }

        $entries = [];
        foreach ($data['entries'] as $index => $entry) {
            $entries[] = ['wallet_id' => $entry['wallet_id'], 'amount_minor' => $sign * $entry['amount_minor'], 'wallet_field' => "entries.{$index}.wallet_id"];
        }

        return $entries;
    }
}
