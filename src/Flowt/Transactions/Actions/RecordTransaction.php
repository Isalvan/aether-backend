<?php

namespace Flowt\Transactions\Actions;

use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\TransactionChanges;
use Flowt\Wallets\Models\WalletDebtEntry;
use Flowt\Wallets\Models\WalletExtraApplication;
use Illuminate\Support\Facades\DB;

/**
 * Registra un movimiento pedido por el usuario: si no indica carteras, las asigna con las reglas
 * automáticas y, en la misma transacción, lo contabiliza. Así los saldos usados para calcular
 * topes y deudas no pueden cambiar entre el cálculo y la contabilización.
 */
class RecordTransaction
{
    public function __construct(private PostTransaction $post, private AllocateAutomatically $allocate) {}

    /**
     * @param  array<string, mixed>  $data  Datos validados del movimiento, sin `entries`.
     * @param  list<array{wallet_id: string, amount_minor: int, wallet_field: string}>|null  $entries  Asientos con signo indicados por el usuario, o null para asignación automática.
     */
    public function execute(string $userId, array $data, ?array $entries): Transaction
    {
        return DB::transaction(function () use ($userId, $data, $entries): Transaction {
            $allocation = null;
            $data['occurred_at'] ??= now()->utc()->toISOString();
            if ($entries === null && $data['kind'] === Transaction::KIND_INCOME) {
                $allocation = $this->allocate->income($userId, $data['amount_minor'], $data['occurred_at'], $data['category_id'] ?? null, $data['concept']);
                $entries = $allocation->entries;
            }
            if ($entries !== null && $data['kind'] === Transaction::KIND_TRANSFER) {
                $entries = $this->allocate->transfer($userId, $entries);
                $data['amount_minor'] = array_sum(array_filter(array_column($entries, 'amount_minor'), fn (int $amount): bool => $amount > 0));
            }
            $data['entries'] = $entries ?? $this->allocate->expense($userId, $data['amount_minor']);

            $transaction = $this->post->execute($userId, $data);
            foreach ($allocation->repayments ?? [] as $repayment) {
                WalletDebtEntry::query()->create([
                    'user_id' => $userId, 'transaction_id' => $transaction->id,
                    'borrower_wallet_id' => $repayment['borrower_wallet_id'], 'lender_wallet_id' => $repayment['lender_wallet_id'],
                    'amount_minor' => -$repayment['amount_minor'],
                ]);
            }
            foreach ($allocation->extras ?? [] as $extra) {
                WalletExtraApplication::query()->create(['user_id' => $userId, 'transaction_id' => $transaction->id, ...$extra]);
            }

            app(TransactionChanges::class)->execute($transaction, 'created');

            return $transaction;
        });
    }
}
