<?php

namespace Flowt\Receipts\Actions;

use Flowt\Receipts\Models\Receipt;
use Flowt\Receipts\ReceiptRejected;
use Flowt\Receipts\ReceiptSplit;
use Flowt\Transactions\Models\Transaction;
use Illuminate\Support\Facades\DB;

/**
 * Guarda o sustituye el detalle de ticket de un gasto propio contabilizado. Si hay personas, calcula el reparto
 * sobre el importe del gasto (lo que se pagó). No toca asientos ni saldos.
 */
class SaveReceipt
{
    /**
     * @param  array{merchant: string, lines: list<array{description: string, quantity: int|float, amount_minor: int, people: list<int>}>, people: list<array{name: string, is_me: bool}>|null, scanned: bool}  $data
     */
    public function execute(string $userId, string $transactionId, array $data): ?Receipt
    {
        return DB::transaction(function () use ($userId, $transactionId, $data): ?Receipt {
            $transaction = Transaction::query()->where('user_id', $userId)->whereKey($transactionId)->lockForUpdate()->first();
            if ($transaction === null) {
                return null;
            }
            if ($transaction->isVoided()) {
                throw new ReceiptRejected('Un movimiento anulado no admite ticket.', 'transaction', 409);
            }
            if ($transaction->status !== Transaction::STATUS_POSTED || $transaction->kind !== Transaction::KIND_EXPENSE) {
                throw new ReceiptRejected('Solo un gasto contabilizado admite ticket.');
            }

            $people = null;
            if ($data['people'] !== null) {
                $amounts = ReceiptSplit::amounts($transaction->amount_minor, $data['lines'], count($data['people']));
                $people = array_map(
                    fn (array $person, int $amount): array => [...$person, 'amount_minor' => $amount],
                    $data['people'], $amounts,
                );
            }

            $receipt = Receipt::query()->where('transaction_id', $transaction->id)->first()
                ?? new Receipt(['user_id' => $userId, 'transaction_id' => $transaction->id]);
            $receipt->fill(['merchant' => $data['merchant'], 'lines' => $data['lines'], 'people' => $people]);
            if ($data['scanned'] && $receipt->scanned_at === null) {
                $receipt->scanned_at = now();
            }
            $receipt->save();

            return $receipt;
        });
    }
}
