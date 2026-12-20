<?php

namespace Flowt\Mail;

use Carbon\CarbonImmutable;
use Flowt\Transactions\TaxKind;
use Illuminate\Support\Str;
use Throwable;

/**
 * Valida cada movimiento extraído por separado, como validate_parsed_data y el bucle de main.py en Flowt:
 * uno inválido se descarta sin tumbar a los demás.
 */
class ValidateMailMovements
{
    /** Máximo de días entre la fecha del movimiento y la del correo. */
    public const MAX_DAYS_FROM_EMAIL = 7;

    /**
     * Devuelve el movimiento listo para contabilizar, o null si Flowt lo descartaría (datos inválidos o fecha
     * a más de siete días del correo). La confianza se comprueba aparte, con el umbral de la cuenta.
     *
     * @param  array<string, mixed>  $movement
     * @param  string  $body  el aviso ya limpio, el mismo texto que recibió la IA
     * @return array{kind: string, amount_minor: int, currency: string, concept: string, occurred_at: string, confidence: int, category_id: string|null, category_confidence: string, cash_withdrawal: bool, suggested_tax_kind: string|null, tax_reviewed: bool}|null
     */
    public function branch(array $movement, string $body, CarbonImmutable $emailDate, string $timezone): ?array
    {
        $kind = $movement['kind'] ?? null;
        $confidence = $movement['confidence'] ?? null;
        $concept = $movement['description'] ?? '';
        $cashWithdrawal = ($movement['cash_withdrawal'] ?? false) === true;
        if (! in_array($kind, ['expense', 'income'], true) || ! is_int($confidence) || $confidence < 0 || $confidence > 100
            || ($movement['currency'] ?? 'EUR') !== 'EUR' || ! array_key_exists('date', $movement)
            || ! is_string($concept) || mb_strlen($concept) > 100) {
            return null;
        }
        $amount = self::amount($movement['amount'] ?? null);
        if ($amount === null || ! self::amountInBody($amount, $body)) {
            return null;
        }
        $date = self::movementDate($movement['date'], $emailDate, $timezone);
        if ($date === null) {
            return null;
        }
        $concept = trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $concept));
        $categoryId = $movement['category_id'] ?? null;
        $taxKind = $movement['tax_kind'] ?? null;

        return [
            // Un reintegro pasa a Efectivo: sale de la cuenta aunque la IA lo marque como ingreso.
            'kind' => $cashWithdrawal ? 'expense' : $kind,
            'amount_minor' => (int) round($amount * 100),
            'currency' => 'EUR',
            'concept' => $concept === '' ? 'Sin concepto' : $concept,
            'occurred_at' => $date->utc()->toISOString(),
            'confidence' => $confidence,
            'category_id' => ! $cashWithdrawal && is_string($categoryId) && Str::isUuid($categoryId) ? $categoryId : null,
            // Como en Flowt, una confianza de categoría ausente o inválida cuenta como baja.
            'category_confidence' => in_array($movement['category_confidence'] ?? null, ['alta', 'media', 'baja'], true) ? $movement['category_confidence'] : 'baja',
            'cash_withdrawal' => $cashWithdrawal,
            // Una propuesta de Renta inválida no invalida el movimiento; sin respuesta, queda para la revisión del histórico.
            'suggested_tax_kind' => $cashWithdrawal ? null : TaxKind::tryFrom(is_string($taxKind) ? $taxKind : '')?->value,
            'tax_reviewed' => ! $cashWithdrawal && is_string($taxKind),
        ];
    }

    /** float(importe) de Flowt: un número o una cadena numérica, mayor que 0 y menor que 100.000. */
    private static function amount(mixed $value): ?float
    {
        if (is_string($value)) {
            $value = trim($value);
            if (! is_numeric($value)) {
                return null;
            }
        } elseif (! is_int($value) && ! is_float($value)) {
            return null;
        }
        $amount = (float) $value;

        return $amount > 0 && $amount < 100000 ? $amount : null;
    }

    /**
     * El importe debe aparecer escrito como número en el aviso: 12,50, 12.50, 1.234,56, 1 234,56 o 30. Se compara el
     * valor exacto en céntimos, no una subcadena de dígitos, para que 12,5 no se acepte por «1.312,50 EUR» de saldo,
     * 125 por «1.250,00» ni 19,12 por la fecha «19.12.2026».
     */
    private static function amountInBody(float $amount, string $body): bool
    {
        return in_array((int) round($amount * 100), self::bodyAmounts($body), true);
    }

    /**
     * Los importes en céntimos que el texto puede estar escribiendo. Cada número se lee entero; un espacio es la
     * única unión débil, así que también cuentan los trozos que separa («3 12,50» puede ser 3 y 12,50).
     *
     * @return list<int>
     */
    public static function bodyAmounts(string $body): array
    {
        preg_match_all('/\d+(?:[.,\x{00A0}\x{202F} ]\d+)*/u', $body, $matches);
        $amounts = [];
        foreach ($matches[0] as $token) {
            $parts = preg_split('/([.,\x{00A0}\x{202F} ])/u', $token, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$token];
            $groups = [];
            $separators = [];
            foreach ($parts as $position => $part) {
                if ($position % 2 === 0) {
                    $groups[] = $part;
                } else {
                    $separators[] = $part;
                }
            }
            $last = count($groups) - 1;
            for ($start = 0; $start <= $last; $start++) {
                if ($start > 0 && ! self::isSpace($separators[$start - 1])) {
                    continue;
                }
                for ($end = $start; $end <= $last; $end++) {
                    if ($end < $last && ! self::isSpace($separators[$end])) {
                        continue;
                    }
                    $value = self::readAmount(array_slice($groups, $start, $end - $start + 1), array_slice($separators, $start, $end - $start));
                    if ($value !== null) {
                        $amounts[] = $value;
                    }
                }
            }
        }

        return array_values(array_unique($amounts));
    }

    /**
     * Un número europeo o inglés en céntimos: decimales de una o dos cifras tras coma o punto, y miles de tres cifras
     * con un mismo separador distinto del decimal. Null si los grupos no forman un importe.
     *
     * @param  list<string>  $groups
     * @param  list<string>  $separators
     */
    private static function readAmount(array $groups, array $separators): ?int
    {
        $decimals = '';
        $decimalSeparator = null;
        $count = count($groups);
        if ($count > 1 && in_array($separators[$count - 2], ['.', ','], true) && strlen($groups[$count - 1]) <= 2) {
            $decimals = (string) array_pop($groups);
            $decimalSeparator = array_pop($separators);
        }
        if (count($groups) > 1) {
            $thousands = array_unique($separators);
            if (count($thousands) !== 1 || in_array($decimalSeparator, $thousands, true) || strlen($groups[0]) > 3
                || count(preg_grep('/^\d{3}$/D', array_slice($groups, 1))) !== count($groups) - 1) {
                return null;
            }
        }
        $integer = ltrim(implode('', $groups), '0');
        if (strlen($integer) > 9) {
            return null;
        }

        return (int) $integer * 100 + (int) str_pad($decimals, 2, '0');
    }

    private static function isSpace(string $separator): bool
    {
        return ! in_array($separator, ['.', ','], true);
    }

    /**
     * La fecha del movimiento como la normaliza main.py: ISO con hora, AAAA-MM-DD o DD/MM/AAAA; si no se
     * entiende, la del correo. Null si queda a más de siete días naturales (en la zona del usuario) del correo.
     */
    public static function movementDate(mixed $value, CarbonImmutable $emailDate, string $timezone): ?CarbonImmutable
    {
        $date = is_string($value) ? self::parseDate($value, $timezone) : null;
        $date ??= $emailDate;
        // Por días del calendario local: una fecha sola (medianoche) de hace siete días no cae por las horas del correo.
        $day = fn (CarbonImmutable $instant): CarbonImmutable => CarbonImmutable::parse($instant->setTimezone($timezone)->toDateString(), 'UTC');
        $days = (int) abs($day($date)->diffInDays($day($emailDate)));

        return $days > self::MAX_DAYS_FROM_EMAIL ? null : $date;
    }

    private static function parseDate(string $value, string $timezone): ?CarbonImmutable
    {
        try {
            if (str_contains($value, 'T')) {
                // Una hora sin desfase es la hora del aviso, en la zona del usuario (no UTC).
                if (preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2})(?:\.\d{1,6})?)?(Z|[+-]\d{2}:?\d{2})?$/D', $value, $parts) !== 1
                    || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
                    || (int) $parts[4] > 23 || (int) $parts[5] > 59 || (int) ($parts[6] ?? 0) > 59) {
                    return null;
                }

                return CarbonImmutable::parse($value, $timezone);
            }
            $separator = str_contains($value, '-') ? '-' : (str_contains($value, '/') ? '/' : null);
            $parts = $separator === null ? [] : explode($separator, $value);
            if (count($parts) !== 3 || preg_grep('/^\s*\+?\d+\s*$/', $parts) !== $parts) {
                return null;
            }
            [$a, $b, $c] = array_map(fn (string $part): int => (int) trim($part), $parts);
            // AAAA-MM-DD, o DD/MM/AAAA y DD/MM/AA como escriben los bancos españoles.
            [$year, $month, $day] = $separator === '-' ? [$a, $b, $c] : [$c < 100 ? $c + 2000 : $c, $b, $a];
            if ($year < 1 || ! checkdate($month, $day, $year)) {
                return null;
            }

            return CarbonImmutable::create($year, $month, $day, 0, 0, 0, $timezone) ?: null;
        } catch (Throwable) {
            return null;
        }
    }
}
