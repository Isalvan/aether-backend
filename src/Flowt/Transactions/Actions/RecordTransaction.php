<?php

namespace Flowt\Transactions\Actions;

use Flowt\Reviews\Models\CategoryWallet;
use Flowt\Reviews\WalletReassignment;
use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\TransactionChanges;
use Flowt\Wallets\Models\Wallet;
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
    public function execute(string $userId, array $data, ?array $entries, string $source = Transaction::SOURCE_MANUAL): Transaction
    {
        return DB::transaction(function () use ($userId, $data, $entries, $source): Transaction {
            $allocation = null;
            $data['occurred_at'] ??= now()->utc()->toISOString();
            if ($entries === null && $data['kind'] === Transaction::KIND_INCOME) {
                $allocation = $this->allocate->income($userId, $data['amount_minor'], $data['occurred_at'], $data['category_id'] ?? $data['suggested_category_id'] ?? null, $data['concept']);
                $entries = $allocation->entries;
            }
            if ($entries !== null && $data['kind'] === Transaction::KIND_TRANSFER) {
                $entries = $this->allocate->transfer($userId, $entries);
                $data['amount_minor'] = array_sum(array_filter(array_column($entries, 'amount_minor'), fn (int $amount): bool => $amount > 0));
            }
            $data['entries'] = $entries ?? $this->categoryWallet($userId, $data) ?? $this->allocate->expense($userId, $data['amount_minor']);

            $transaction = $this->post->execute($userId, $data, $source);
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

    /**
     * Gasto sin cartera con una categoría asignada a una cartera en Ajustes (regla categoría → cartera de Flowt):
     * sale de esa cartera si sigue activa, admite gastos y es de la divisa del movimiento.
     *
     * @param  array<string, mixed>  $data
     * @return list<array{wallet_id: string, amount_minor: int, wallet_field: string}>|null
     */
    private function categoryWallet(string $userId, array $data): ?array
    {
        if ($data['kind'] !== Transaction::KIND_EXPENSE || ($data['category_id'] ?? null) === null) {
            return null;
        }
        $walletId = CategoryWallet::mapFor($userId)[strtolower((string) $data['category_id'])] ?? null;
        if ($walletId === null) {
            return null;
        }
        // Mismo orden de bloqueo que el reparto automático.
        Wallet::query()->where('user_id', $userId)->orderBy('id')->lockForUpdate()->get();
        $wallet = Wallet::query()->where('user_id', $userId)->whereKey($walletId)->first();
        if ($wallet === null || ! WalletReassignment::takesExpenses($wallet) || $wallet->currency !== ($data['currency'] ?? config('flowt.currencies')[0])) {
            return null;
        }

        return [['wallet_id' => $wallet->id, 'amount_minor' => -$data['amount_minor'], 'wallet_field' => 'wallet_id']];
    }
}
