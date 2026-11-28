<?php

namespace Flowt\Receipts\Http;

use Flowt\Receipts\Models\Receipt;

class ReceiptResource
{
    /** @return array<string, mixed> */
    public static function make(Receipt $receipt, int $totalMinor): array
    {
        $linesTotal = array_sum(array_column($receipt->lines, 'amount_minor'));

        return [
            'transaction_id' => $receipt->transaction_id,
            'merchant' => $receipt->merchant,
            'total_minor' => $totalMinor,
            'lines_total_minor' => $linesTotal,
            'difference_minor' => $totalMinor - $linesTotal,
            'lines' => $receipt->lines,
            'people' => $receipt->people,
            'scanned_at' => $receipt->scanned_at?->copy()->utc()->toISOString(),
            'created_at' => $receipt->created_at->copy()->utc()->toISOString(),
            'updated_at' => $receipt->updated_at->copy()->utc()->toISOString(),
        ];
    }
}
