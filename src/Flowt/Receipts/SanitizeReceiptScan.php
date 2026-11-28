<?php

namespace Flowt\Receipts;

use Flowt\Receipts\Http\ReceiptInput;

/**
 * Valida la lectura del modelo, que no es confiable. Mismas reglas que `ticketDomain.js` de la aplicación Flowt:
 * importes a céntimos redondeando la mitad lejos de cero, total entre 0,01 € y 10 000 €, hasta 150 líneas,
 * textos de hasta 120 caracteres, fecha futura o ilegible a null y categoría solo si está en el catálogo.
 */
class SanitizeReceiptScan
{
    public const NOT_A_RECEIPT = 'No he podido leer el ticket. Prueba con más luz y el ticket entero.';

    public const MAX_SCAN_TOTAL_MINOR = 1_000_000;

    /**
     * @param  array<string, string>  $categories  Identificador => etiqueta de las categorías de gasto de la cuenta.
     * @return array{merchant: string, date: string|null, total_minor: int, currency: string, category: array{id: string, label: string}|null, lines: list<array{description: string, quantity: int|float, amount_minor: int}>, lines_total_minor: int, difference_minor: int, balanced: bool}
     */
    public function execute(mixed $raw, string $today, array $categories): array
    {
        if (! is_array($raw) || array_is_list($raw) || ($raw['es_ticket'] ?? null) === false) {
            throw self::notAReceipt();
        }
        $merchant = self::label($raw['comercio'] ?? null);
        $lines = $raw['lineas'] ?? null;
        if ($merchant === '' || ! is_array($lines) || ! array_is_list($lines) || $lines === [] || count($lines) > ReceiptInput::MAX_LINES) {
            throw self::notAReceipt();
        }
        $total = self::cents(self::number($raw['total'] ?? null));
        if ($total <= 0 || $total > self::MAX_SCAN_TOTAL_MINOR) {
            throw self::notAReceipt();
        }
        $clean = [];
        foreach ($lines as $line) {
            $description = is_array($line) ? self::label($line['descripcion'] ?? null) : '';
            if ($description === '') {
                throw self::notAReceipt();
            }
            /** @var array<string, mixed> $line */
            $quantity = self::number($line['cantidad'] ?? 1);
            $amount = self::cents(self::number($line['importe'] ?? null));
            if ($quantity <= 0 || $quantity > 100000 || abs($amount) > ReceiptInput::MAX_LINE_MINOR) {
                throw self::notAReceipt();
            }
            $clean[] = ['description' => $description, 'quantity' => $quantity, 'amount_minor' => $amount];
        }
        $currency = is_string($raw['moneda'] ?? null) ? strtoupper(trim($raw['moneda'])) : '';
        if (preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            throw self::notAReceipt();
        }
        $categoryId = is_string($raw['category_id'] ?? null) ? strtolower(trim($raw['category_id'])) : null;
        $linesTotal = array_sum(array_column($clean, 'amount_minor'));

        return [
            'merchant' => $merchant, 'date' => self::date($raw['fecha'] ?? null, $today), 'total_minor' => $total, 'currency' => $currency,
            'category' => $categoryId !== null && isset($categories[$categoryId]) ? ['id' => $categoryId, 'label' => $categories[$categoryId]] : null,
            'lines' => $clean, 'lines_total_minor' => $linesTotal, 'difference_minor' => $total - $linesTotal,
            'balanced' => abs($total - $linesTotal) <= 5,
        ];
    }

    public static function notAReceipt(): ReceiptRejected
    {
        return new ReceiptRejected(self::NOT_A_RECEIPT, 'image');
    }

    private static function label(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }
        $clean = trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $value));

        return trim(mb_substr($clean, 0, 120));
    }

    private static function number(mixed $value): int|float
    {
        if (is_string($value) && preg_match('/^-?\d+(?:[.,]\d+)?$/D', trim($value)) === 1) {
            $value = (float) str_replace(',', '.', trim($value));
        }
        if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value) || abs($value) > 1_000_000) {
            throw self::notAReceipt();
        }

        return $value;
    }

    /** Mitad lejos de cero, también en descuentos. */
    private static function cents(int|float $value): int
    {
        return (int) (($value <=> 0) * floor(abs($value) * 100 + 0.5 + 1e-8));
    }

    private static function date(mixed $value, string $today): ?string
    {
        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $match) !== 1) {
            return null;
        }

        return checkdate((int) $match[2], (int) $match[3], (int) $match[1]) && $value <= $today && $value >= '1970-01-01' ? $value : null;
    }
}
