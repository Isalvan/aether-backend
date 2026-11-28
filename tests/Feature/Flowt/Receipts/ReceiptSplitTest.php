<?php

use Flowt\Receipts\ReceiptSplit;

/** Mismos casos que src/utils/ticketSplit.test.ts de la aplicación Flowt, en céntimos. */
function receiptLines(array $amounts, array $people = []): array
{
    return array_map(fn (int $amount, int $index): array => ['amount_minor' => $amount, 'people' => $people[$index] ?? []], $amounts, array_keys($amounts));
}

it('reparte las líneas sin asignar entre todas con restos estables', function () {
    expect(ReceiptSplit::amounts(1000, receiptLines([1000]), 3))->toBe([334, 333, 333])
        ->and(ReceiptSplit::amounts(3, receiptLines([1, 1, 1]), 2))->toBe([2, 1]);
});

it('divide las líneas compartidas y reparte la diferencia en proporción', function () {
    expect(ReceiptSplit::amounts(2700, receiptLines([1000, 2000], [[0], [1, 2]]), 3))->toBe([900, 900, 900])
        ->and(ReceiptSplit::amounts(900, receiptLines([800, 200], [[0], [1]]), 2))->toBe([720, 180]);
});

it('admite cupones, subtotales cero, sin líneas e índices inválidos', function () {
    expect(ReceiptSplit::amounts(900, receiptLines([1000, -100], [[0], []]), 2))->toBe([950, -50])
        ->and(ReceiptSplit::amounts(100, receiptLines([0]), 3))->toBe([34, 33, 33])
        ->and(ReceiptSplit::amounts(100, [], 3))->toBe([34, 33, 33])
        ->and(ReceiptSplit::amounts(1000, receiptLines([1000], [[1, 1, 22, -1]]), 3))->toBe([0, 1000, 0]);
});

it('conserva el total con 150 líneas, descuentos y hasta 12 personas', function () {
    $amounts = array_map(fn (int $i): int => $i % 7 ? $i * 10 : -$i * 5, range(0, 149));
    foreach (range(1, 12) as $size) {
        $people = array_map(fn (int $i): array => $i % 3 ? [] : [$i % $size], range(0, 149));
        expect(array_sum(ReceiptSplit::amounts(83791, receiptLines($amounts, $people), $size)))->toBe(83791);
    }
});

it('conserva el total con importes en el máximo de un movimiento', function () {
    $total = ReceiptSplit::MAX_TOTAL_MINOR;
    $shares = ReceiptSplit::amounts($total, receiptLines([1_000_000, -1_000_000, 999_999], [[0], [1, 2], []]), 12);
    expect(array_sum($shares))->toBe($total);
});

it('rechaza totales y número de personas inválidos', function (int $total, int $people) {
    ReceiptSplit::amounts($total, receiptLines([1000]), $people);
})->with([[1000, 0], [1000, 13], [0, 3], [-5, 3], [ReceiptSplit::MAX_TOTAL_MINOR + 1, 3]])->throws(InvalidArgumentException::class);
