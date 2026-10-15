<?php

namespace Flowt\Imports;

use DateTimeImmutable;
use DateTimeZone;
use Exception;

class SourceValue
{
    /** Decimal de diez posiciones; a partir de aquí toda la aritmética es entera. */
    public static function minor(mixed $value, ?ImportReport $report = null, string $id = '', string $roundingReason = 'importe_redondeado'): int
    {
        if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value)) {
            throw new ImportSkipped('importe_invalido');
        }
        $decimal = number_format($value, 10, '.', '');
        $negative = str_starts_with($decimal, '-');
        [$whole, $fraction] = explode('.', ltrim($decimal, '-'));
        if (strlen($whole) > 10 || (int) $whole > 10_000_000_000) {
            throw new ImportSkipped('importe_fuera_de_rango');
        }
        if (trim(substr($fraction, 2), '0') !== '') {
            $report?->incident($roundingReason, $id);
        }
        $minor = (int) $whole * 100 + (int) substr($fraction, 0, 2) + ((int) $fraction[2] >= 5 ? 1 : 0);
        if ($minor > (int) config('flowt.max_amount_minor')) {
            throw new ImportSkipped('importe_fuera_de_rango');
        }

        return $negative ? -$minor : $minor;
    }

    public static function date(mixed $value): string
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|\+00:00))?$/D', $value) !== 1) {
            throw new ImportSkipped('fecha_ausente_o_invalida');
        }
        try {
            $date = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (Exception) {
            throw new ImportSkipped('fecha_ausente_o_invalida');
        }
        $errors = DateTimeImmutable::getLastErrors();
        if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            throw new ImportSkipped('fecha_ausente_o_invalida');
        }

        return $date->format('Y-m-d\TH:i:s.u\Z');
    }

    public static function text(mixed $value, int $maximum): string
    {
        if (! is_string($value) || trim($value) === '' || mb_strlen($value) > $maximum) {
            throw new ImportSkipped('texto_ausente_o_invalido');
        }

        return trim($value);
    }

    public static function boolean(mixed $value): bool
    {
        return is_bool($value) ? $value : throw new ImportSkipped('marca_booleana_invalida');
    }

    /** Campos descriptivos originales: se conserva incluso la cadena vacía. */
    public static function description(mixed $value, int $maximum): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value) || mb_strlen($value) > $maximum) {
            throw new ImportSkipped('texto_descriptivo_invalido');
        }

        return $value;
    }

    public static function hash(array $document): string
    {
        return hash('sha256', json_encode(self::normalize($document), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    private static function normalize(array $value): array
    {
        unset($value['updated_at']);
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::normalize($item);
            } elseif (is_int($item) || is_float($item)) {
                $value[$key] = ['decimal' => number_format($item, 10, '.', '')];
            }
        }

        return $value;
    }
}
