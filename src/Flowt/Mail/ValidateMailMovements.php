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
        if ($amount === null) {
            return null;
        }
        $amountMinor = (int) round($amount * 100);
        if ($amountMinor <= 0 || ! self::amountInBody($amountMinor, $body)) {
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
            'amount_minor' => $amountMinor,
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
     * Comprueba que el importe (en céntimos) aparece en el cuerpo como un número completo,
     * en formato español (1.234,56), inglés (1,234.56) o con separador de miles por espacio (1 234,56).
     */
    public static function amountInBody(int $amountMinor, string $body): bool
    {
        if ($amountMinor <= 0) {
            return false;
        }
        $pattern = '/(?<![\d.,])(?:(?<!\d[\/:-])[1-9]\d{0,2}(?:[\x20\x{00A0}\x{202F}]\d{3}(?!\d))+(?:[.,]\d+)*|\d+(?:[.,]\d+)*)/u';
        if (preg_match_all($pattern, $body, $matches) < 1) {
            return false;
        }
        foreach ($matches[0] as $token) {
            if (self::parseAmountMinor($token) === $amountMinor) {
                return true;
            }
        }

        return false;
    }

    private static function parseAmountMinor(string $token): ?int
    {
        if (preg_match('/^(\d+)$/', $token, $parts) === 1) {
            return self::minorFromParts($parts[1], '00');
        }
        if (preg_match('/^(\d+)[.,](\d{1,2})$/', $token, $parts) === 1) {
            return self::minorFromParts($parts[1], $parts[2]);
        }
        if (preg_match('/^([1-9]\d{0,2}(?:\.\d{3})+)(?:,(\d{1,2}))?$/', $token, $parts) === 1
            || preg_match('/^([1-9]\d{0,2}(?:,\d{3})+)(?:\.(\d{1,2}))?$/', $token, $parts) === 1
            || preg_match('/^([1-9]\d{0,2}(?:[\x20\x{00A0}\x{202F}]\d{3})+)(?:[.,](\d{1,2}))?$/u', $token, $parts) === 1) {
            return self::minorFromParts((string) preg_replace('/\D+/u', '', $parts[1]), $parts[2] ?? '00');
        }

        return null;
    }

    private static function minorFromParts(string $whole, string $fraction): ?int
    {
        $digits = ltrim($whole, '0');
        if (strlen($digits) > 9) {
            return null;
        }

        return ((int) ($digits === '' ? '0' : $digits)) * 100 + (int) str_pad($fraction, 2, '0');
    }

    /**
     * La fecha del movimiento como la normaliza main.py: ISO con hora, AAAA-MM-DD o DD/MM/AAAA; si no se
     * entiende, la del correo. Null si queda a más de siete días de la fecha del correo.
     */
    public static function movementDate(mixed $value, CarbonImmutable $emailDate, string $timezone): ?CarbonImmutable
    {
        $date = is_string($value) ? self::parseDate($value, $timezone) : null;
        $date ??= $emailDate;
        // timedelta.days de Python redondea hacia abajo.
        $days = (int) floor(($date->getTimestamp() - $emailDate->getTimestamp()) / 86400);

        return abs($days) > self::MAX_DAYS_FROM_EMAIL ? null : $date;
    }

    private static function parseDate(string $value, string $timezone): ?CarbonImmutable
    {
        try {
            if (str_contains($value, 'T')) {
                // datetime.fromisoformat: sin desfase cuenta como UTC.
                if (preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2})(?:\.\d{1,6})?)?(Z|[+-]\d{2}:?\d{2})?$/D', $value, $parts) !== 1
                    || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
                    || (int) $parts[4] > 23 || (int) $parts[5] > 59 || (int) ($parts[6] ?? 0) > 59) {
                    return null;
                }

                return CarbonImmutable::parse($value, 'UTC');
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
