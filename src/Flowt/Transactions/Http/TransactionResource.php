<?php

namespace Flowt\Transactions\Http;

use Flowt\Subscriptions\Models\Subscription;
use Flowt\Transactions\Models\FinancialAccount;
use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\Models\TransactionEntry;
use Flowt\Transactions\TaxKind;
use Flowt\Transactions\TransactionCompensations;

/**
 * Forma pública de un movimiento. En listados se cargan `entries.wallet`, `category`, `subscription` y `financialAccount` en lote.
 */
class TransactionResource
{
    /**
     * @param  array<string, array{compensated_minor: int, available_minor: int, compensations: list<array{transaction_id: string, concept: string, kind: string, amount_minor: int}>}>|null  $compensations  Datos del lote en listados; una lectura individual si se omiten.
     * @return array<string, mixed>
     */
    public static function make(Transaction $transaction, ?array $compensations = null): array
    {
        $compensations ??= app(TransactionCompensations::class)->forTransactions($transaction->user_id, [$transaction]);
        $compensation = $compensations[$transaction->id] ?? ['compensated_minor' => 0, 'available_minor' => $transaction->amount_minor, 'compensations' => []];
        $category = $transaction->category;
        $transaction->loadMissing('subscription');
        /** @var Subscription|null $subscription */
        $subscription = $transaction->getRelation('subscription');
        $transaction->loadMissing('financialAccount');
        /** @var FinancialAccount|null $financialAccount */
        $financialAccount = $transaction->getRelation('financialAccount');

        return [
            'id' => $transaction->id, 'kind' => $transaction->kind, 'status' => $transaction->status,
            'concept' => $transaction->concept, 'amount_minor' => $transaction->amount_minor, 'currency' => $transaction->currency,
            'compensated_minor' => $compensation['compensated_minor'],
            'net_amount_minor' => $compensation['available_minor'], 'compensations' => $compensation['compensations'],
            'occurred_at' => $transaction->occurred_at->copy()->utc()->toISOString(),
            'category' => $category === null ? null : ['id' => $category->id, 'label' => $category->label],
            'subscription' => $subscription === null ? null : ['id' => $subscription->id, 'name' => $subscription->name],
            'financial_account' => $financialAccount === null ? null : ['id' => $financialAccount->id, 'name' => $financialAccount->name],
            'original_concept' => $transaction->original_concept,
            'notes' => $transaction->notes, 'source' => $transaction->source,
            'tax' => self::tax($transaction),
            'entries' => array_map(fn (TransactionEntry $entry): array => [
                'wallet_id' => $entry->wallet_id, 'wallet_name' => $entry->wallet?->name, 'amount_minor' => $entry->amount_minor,
            ], $transaction->netEntries()),
            'review' => [
                'version' => (string) $transaction->review_version,
                'protected_fields' => $transaction->review_protected_fields ?? [],
                'provenance' => (object) ($transaction->field_provenance ?? []),
            ],
            'created_at' => $transaction->created_at->copy()->utc()->toISOString(),
            'updated_at' => $transaction->updated_at->copy()->utc()->toISOString(),
            'voided_at' => $transaction->voided_at?->copy()->utc()->toISOString(),
        ];
    }

    /**
     * Marca «Renta»: kind es lo que cuenta (la marca del usuario o, sin ella, la propuesta de la IA).
     *
     * @return array{kind: string|null, label: string|null, source: string|null, user_mark: string|null, suggested: string|null}
     */
    private static function tax(Transaction $transaction): array
    {
        $effective = TaxKind::effective($transaction);

        return [
            'kind' => $effective?->value, 'label' => $effective?->label(),
            'source' => $effective === null ? null : ($transaction->tax_kind !== null ? 'user' : 'ai'),
            'user_mark' => $transaction->tax_kind, 'suggested' => $transaction->suggested_tax_kind,
        ];
    }
}
