<?php

namespace Flowt\Receipts;

use Brick\Math\BigInteger;
use InvalidArgumentException;

/**
 * Reparto exacto de un ticket entre personas, en unidades mínimas. Misma regla que la aplicación Flowt:
 * - una línea con varias personas se divide a partes iguales; sin personas, entre todas;
 * - la diferencia entre el total y la suma de las líneas (descuentos globales, redondeos) se reparte
 *   en proporción al subtotal positivo de cada persona (o a partes iguales si nadie tiene subtotal positivo);
 * - los céntimos sobrantes van por mayor resto, con desempate estable por orden de persona.
 * La suma de las partes es siempre exactamente el total.
 */
final class ReceiptSplit
{
    public const MAX_PEOPLE = 12;

    /** Igual que el máximo de un movimiento; mantiene total · UNIT dentro de un entero de 64 bits. */
    public const MAX_TOTAL_MINOR = 1_000_000_000_000;

    /** Mínimo común múltiplo de 1..12: conserva las fracciones de céntimo hasta el redondeo final. */
    private const UNIT = 27720;

    /**
     * @param  list<array{amount_minor: int, people?: list<int>}>  $lines
     * @return list<int> Parte de cada persona, en el mismo orden.
     */
    public static function amounts(int $totalMinor, array $lines, int $peopleCount): array
    {
        if ($peopleCount < 1 || $peopleCount > self::MAX_PEOPLE) {
            throw new InvalidArgumentException('El reparto necesita entre 1 y 12 personas.');
        }
        if ($totalMinor <= 0 || $totalMinor > self::MAX_TOTAL_MINOR) {
            throw new InvalidArgumentException('El total del ticket no es válido.');
        }

        $everyone = range(0, $peopleCount - 1);
        $subtotals = array_fill(0, $peopleCount, 0);
        foreach ($lines as $line) {
            $selected = array_values(array_unique(array_filter(
                $line['people'] ?? [],
                fn (mixed $index): bool => is_int($index) && $index >= 0 && $index < $peopleCount,
            )));
            $indices = $selected === [] ? $everyone : $selected;
            // UNIT es divisible entre cualquier número de personas de 1 a 12: la división es exacta.
            $share = intdiv($line['amount_minor'] * self::UNIT, count($indices));
            foreach ($indices as $person) {
                $subtotals[$person] += $share;
            }
        }

        $difference = $totalMinor * self::UNIT - array_sum($subtotals);
        $weights = array_map(fn (int $subtotal): int => max($subtotal, 0), $subtotals);
        if (array_sum($weights) === 0) {
            $weights = array_fill(0, $peopleCount, 1);
        }
        $weightSum = BigInteger::of(array_sum($weights));
        $denominator = $weightSum->multipliedBy(self::UNIT);

        $amounts = [];
        $remainders = [];
        foreach ($subtotals as $person => $subtotal) {
            // parte = (subtotal + diferencia · peso / suma de pesos) / UNIT, redondeada hacia abajo.
            $numerator = BigInteger::of($subtotal)->multipliedBy($weightSum)
                ->plus(BigInteger::of($difference)->multipliedBy($weights[$person]));
            $quotient = $numerator->quotient($denominator);
            if ($numerator->remainder($denominator)->isNegative()) {
                $quotient = $quotient->minus(1);
            }
            $amounts[$person] = $quotient->toInt();
            $remainders[$person] = $numerator->minus($quotient->multipliedBy($denominator));
        }

        $order = $everyone;
        usort($order, fn (int $a, int $b): int => $remainders[$b]->compareTo($remainders[$a]) ?: $a <=> $b);
        $rest = $totalMinor - array_sum($amounts);
        for ($i = 0; $i < $rest; $i++) {
            $amounts[$order[$i]]++;
        }

        return $amounts;
    }
}
