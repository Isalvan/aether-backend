<?php

namespace Flowt\Transactions;

use Flowt\Mail\Models\BankEmail;
use Flowt\Receipts\Models\Receipt;
use Flowt\Transactions\Http\TransactionResource;
use Flowt\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Lo necesario para revisar un movimiento sin componer varias consultas: el movimiento, el correo del banco del que
 * salió, si tiene ticket y los movimientos anteriores con el mismo concepto (con la categoría que se les dio).
 */
class TransactionContext
{
    public const SIMILAR_LIMIT = 10;

    public const SIMILAR_DAYS = 365;

    /** @return array<string, mixed>|null */
    public function forTransaction(string $userId, string $transactionId): ?array
    {
        $transaction = Transaction::query()->where('user_id', $userId)->whereKey($transactionId)
            ->with(['entries.wallet', 'category', 'subscription', 'financialAccount'])->first();
        if ($transaction === null) {
            return null;
        }

        $email = BankEmail::query()->where('user_id', $userId)
            ->whereIn('id', DB::table('flowt_mail_movements')->where('transaction_id', $transaction->id)->select('bank_email_id'))
            ->first(['id', 'sender', 'subject', 'received_at', 'status']);

        $concepts = array_values(array_unique(array_filter([
            mb_strtolower(trim($transaction->concept)), $transaction->original_concept === null ? null : mb_strtolower(trim($transaction->original_concept)),
        ])));
        $similar = Transaction::query()->where('user_id', $userId)->where('status', Transaction::STATUS_POSTED)
            ->whereKeyNot($transaction->id)->where('kind', $transaction->kind)
            ->where('occurred_at', '>=', $transaction->occurred_at->copy()->subDays(self::SIMILAR_DAYS)->utc()->toISOString())
            ->where(fn (Builder $query) => $query->whereIn(DB::raw('LOWER(TRIM(concept))'), $concepts)
                ->orWhereIn(DB::raw('LOWER(TRIM(original_concept))'), $concepts))
            ->with('category')->orderByDesc('occurred_at')->orderByDesc('id')->limit(self::SIMILAR_LIMIT)->get();

        $categories = [];
        foreach ($similar as $other) {
            $key = $other->category_id ?? '';
            $categories[$key] ??= ['category_id' => $other->category_id, 'label' => $other->category_id === null ? 'Sin categoría' : $other->category->label, 'count' => 0];
            $categories[$key]['count']++;
        }
        usort($categories, fn (array $a, array $b): int => [$b['count'], $a['label']] <=> [$a['count'], $b['label']]);

        return [
            'transaction' => TransactionResource::make($transaction),
            'bank_email' => $email === null ? null : [
                'id' => $email->id, 'sender' => $email->sender, 'subject' => $email->subject, 'status' => $email->status,
                'received_at' => $email->received_at?->copy()->utc()->toISOString(),
            ],
            'has_receipt' => Receipt::query()->where('user_id', $userId)->where('transaction_id', $transaction->id)->exists(),
            'similar' => $similar->map(fn (Transaction $other): array => [
                'id' => $other->id, 'concept' => $other->concept, 'amount_minor' => $other->amount_minor, 'currency' => $other->currency,
                'occurred_at' => $other->occurred_at->copy()->utc()->toISOString(),
                'category' => $other->category === null ? null : ['id' => $other->category->id, 'label' => $other->category->label],
            ])->all(),
            'similar_categories' => $categories,
        ];
    }
}
