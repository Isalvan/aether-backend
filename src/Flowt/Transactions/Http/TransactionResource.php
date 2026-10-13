<?php

namespace Flowt\Transactions\Http;

use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\Models\TransactionEntry;

/**
 * Forma pública de un movimiento. Requiere las relaciones `entries.wallet` y `category` ya cargadas.
 */
class TransactionResource
{
    /** @return array<string, mixed> */
    public static function make(Transaction $transaction): array
    {
        $category = $transaction->category;

        return [
            'id' => $transaction->id, 'kind' => $transaction->kind, 'status' => $transaction->status,
            'concept' => $transaction->concept, 'amount_minor' => $transaction->amount_minor, 'currency' => $transaction->currency,
            'occurred_at' => $transaction->occurred_at->copy()->utc()->toISOString(),
            'category' => $category === null ? null : ['id' => $category->id, 'label' => $category->label],
            'notes' => $transaction->notes, 'source' => $transaction->source,
            'entries' => $transaction->entries->map(fn (TransactionEntry $entry): array => [
                'wallet_id' => $entry->wallet_id, 'wallet_name' => $entry->wallet?->name, 'amount_minor' => $entry->amount_minor,
            ])->all(),
            'created_at' => $transaction->created_at->copy()->utc()->toISOString(),
            'updated_at' => $transaction->updated_at->copy()->utc()->toISOString(),
            'voided_at' => $transaction->voided_at?->copy()->utc()->toISOString(),
        ];
    }
}
