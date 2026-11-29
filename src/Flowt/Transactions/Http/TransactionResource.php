<?php

namespace Flowt\Transactions\Http;

use Flowt\Categories\Models\Category;
use Flowt\Receipts\Http\ReceiptResource;
use Flowt\Receipts\Models\Receipt;
use Flowt\Receipts\ReceiptPayments;
use Flowt\Subscriptions\Models\Subscription;
use Flowt\Transactions\Models\FinancialAccount;
use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\Models\TransactionDismissal;
use Flowt\Transactions\Models\TransactionEntry;
use Flowt\Transactions\TaxKind;
use Flowt\Transactions\TransactionCompensations;

/**
 * Forma pública de un movimiento. En listados se cargan en lote las relaciones de RELATIONS.
 */
class TransactionResource
{
    public const RELATIONS = ['entries.wallet', 'category', 'subscription', 'financialAccount', 'suggestedCategory', 'receipt', 'dismissals'];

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
        $transaction->loadMissing(['suggestedCategory', 'receipt', 'dismissals']);
        /** @var Category|null $suggested */
        $suggested = $transaction->getRelation('suggestedCategory');
        /** @var Receipt|null $receipt */
        $receipt = $transaction->getRelation('receipt');
        $dismissed = fn (string $kind): array => $transaction->dismissals->where('kind', $kind)
            ->sortBy([['created_at', 'asc'], ['id', 'asc']])->pluck('other_transaction_id')->values()->all();

        return [
            'id' => $transaction->id, 'kind' => $transaction->kind, 'status' => $transaction->status,
            'concept' => $transaction->concept, 'amount_minor' => $transaction->amount_minor, 'currency' => $transaction->currency,
            'compensated_minor' => $compensation['compensated_minor'],
            'net_amount_minor' => $compensation['available_minor'], 'compensations' => $compensation['compensations'],
            'occurred_at' => $transaction->occurred_at->copy()->utc()->toISOString(),
            'category' => $category === null ? null : ['id' => $category->id, 'code' => $category->code, 'label' => $category->label],
            'suggested_category' => $suggested === null || $transaction->suggested_category_confidence === null ? null : [
                'id' => $suggested->id, 'code' => $suggested->code, 'label' => $suggested->label, 'confidence' => $transaction->suggested_category_confidence,
            ],
            'is_internal' => $transaction->is_internal,
            'subscription' => $subscription === null ? null : ['id' => $subscription->id, 'name' => $subscription->name],
            'financial_account' => $financialAccount === null ? null : ['id' => $financialAccount->id, 'name' => $financialAccount->name],
            'original_concept' => $transaction->original_concept,
            'notes' => $transaction->notes, 'source' => $transaction->source,
            'tax' => self::tax($transaction),
            'receipt' => $receipt === null ? null
                : ReceiptResource::make($receipt, $transaction->amount_minor, ReceiptPayments::paidFromLinks($receipt, $compensation['compensations'])),
            'dismissed_duplicate_ids' => $dismissed(TransactionDismissal::KIND_DUPLICATE),
            'dismissed_compensation_ids' => $dismissed(TransactionDismissal::KIND_COMPENSATION),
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
