<?php

namespace Flowt\Receipts\Http;

use Closure;
use Flowt\Receipts\ReceiptSplit;

/**
 * Validación del detalle de ticket. Los importes son enteros JSON en unidades mínimas; las personas de cada
 * línea son índices de `people`. Una línea sin personas se reparte entre todas.
 */
class ReceiptInput
{
    public const MAX_LINES = 150;

    public const MAX_LINE_MINOR = 1_000_000;

    /** @return array<string, mixed> */
    public static function receiptRules(): array
    {
        return [
            'merchant' => ['required', 'string', 'min:1', 'max:120', 'not_regex:/[\p{Cc}\p{Cf}]/u'],
            'scanned' => ['sometimes', 'boolean'],
            ...self::lineRules(true),
            ...self::peopleRules(false),
        ];
    }

    /** @return array<string, mixed> */
    public static function splitRules(): array
    {
        return [
            'total_minor' => ['required', self::integer(1, min(ReceiptSplit::MAX_TOTAL_MINOR, (int) config('flowt.max_amount_minor')))],
            ...self::lineRules(false),
            ...self::peopleRules(true),
        ];
    }

    /**
     * Comprobaciones que dependen de varios campos. Devuelve errores con el formato de Laravel.
     *
     * @param  array{lines: list<array{people?: list<int>}>, people?: list<array{name: string, is_me?: bool}>|null}  $data
     * @return array<string, list<string>>
     */
    public static function crossErrors(array $data): array
    {
        $errors = [];
        $people = $data['people'] ?? null;
        $count = $people === null ? 0 : count($people);
        if ($people !== null && count(array_filter($people, fn (array $person): bool => (bool) ($person['is_me'] ?? false))) > 1) {
            $errors['people'] = ['Solo una persona puede ser «yo».'];
        }
        foreach ($data['lines'] as $index => $line) {
            foreach ($line['people'] ?? [] as $person) {
                if ($person >= $count) {
                    $errors["lines.{$index}.people"] = [$people === null
                        ? 'Para asignar personas a una línea hay que indicar people.'
                        : 'La persona asignada no existe en people.'];
                    break;
                }
            }
        }

        return $errors;
    }

    /**
     * @param  list<array{description?: string, quantity?: int|float, amount_minor: int, people?: list<int>}>  $lines
     * @return list<array{description: string, quantity: int|float, amount_minor: int, people: list<int>}>
     */
    public static function normalizeLines(array $lines): array
    {
        return array_map(fn (array $line): array => [
            'description' => trim((string) ($line['description'] ?? '')),
            'quantity' => $line['quantity'] ?? 1,
            'amount_minor' => $line['amount_minor'],
            'people' => array_values(array_unique($line['people'] ?? [])),
        ], $lines);
    }

    /**
     * @param  list<array{name: string, is_me?: bool}>  $people
     * @return list<array{name: string, is_me: bool}>
     */
    public static function normalizePeople(array $people): array
    {
        return array_map(fn (array $person): array => [
            'name' => trim($person['name']), 'is_me' => (bool) ($person['is_me'] ?? false),
        ], $people);
    }

    /** @return array<string, mixed> */
    private static function lineRules(bool $described): array
    {
        return [
            'lines' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_LINES],
            'lines.*' => ['required', $described ? 'array:description,quantity,amount_minor,people' : 'array:amount_minor,people'],
            ...($described ? [
                'lines.*.description' => ['required', 'string', 'min:1', 'max:120', 'not_regex:/[\p{Cc}\p{Cf}]/u'],
                'lines.*.quantity' => ['sometimes', 'numeric', 'gt:0', 'max:100000'],
            ] : []),
            'lines.*.amount_minor' => ['required', self::integer(-self::MAX_LINE_MINOR, self::MAX_LINE_MINOR)],
            'lines.*.people' => ['sometimes', 'array', 'list', 'max:'.ReceiptSplit::MAX_PEOPLE],
            'lines.*.people.*' => ['required', self::integer(0, ReceiptSplit::MAX_PEOPLE - 1)],
        ];
    }

    /** @return array<string, mixed> */
    private static function peopleRules(bool $required): array
    {
        return [
            'people' => [$required ? 'required' : 'sometimes', ...($required ? [] : ['nullable']), 'array', 'list', 'min:1', 'max:'.ReceiptSplit::MAX_PEOPLE],
            'people.*' => ['required', 'array:name,is_me'],
            'people.*.name' => ['required', 'string', 'min:1', 'max:60', 'distinct:ignore_case', 'not_regex:/[\p{Cc}\p{Cf}]/u'],
            'people.*.is_me' => ['sometimes', 'boolean:strict'],
        ];
    }

    private static function integer(int $min, int $max): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($min, $max): void {
            if (! is_int($value) || $value < $min || $value > $max) {
                $fail("Debe ser un número JSON entero entre {$min} y {$max}.");
            }
        };
    }
}
