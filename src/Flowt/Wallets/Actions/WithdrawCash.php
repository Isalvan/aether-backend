<?php

namespace Flowt\Wallets\Actions;

use Flowt\Transactions\Actions\PostTransaction;
use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\TransactionChanges;
use Flowt\Wallets\Exceptions\WalletException;
use Flowt\Wallets\Models\Wallet;
use Flowt\Wallets\WalletBalances;
use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;

/**
 * Retirada en cajero, como `create_cash_withdrawal` de Flowt: pasa el importe de una cartera de banco a la de Efectivo
 * de su divisa (que se crea si no existe) con un traspaso, así que no cuenta como gasto ni como ingreso.
 */
class WithdrawCash
{
    public function __construct(private PostTransaction $post, private CreateWallet $createWallet, private WalletBalances $balances) {}

    /** @return array{wallet: Wallet, transaction: Transaction} La cartera de Efectivo y el traspaso. */
    public function execute(User $user, string $sourceId, int $amountMinor, string $concept, ?string $occurredAt = null): array
    {
        return DB::transaction(function () use ($user, $sourceId, $amountMinor, $concept, $occurredAt): array {
            Wallet::query()->where('user_id', $user->id)->orderBy('id')->lockForUpdate()->get();
            $source = Wallet::query()->where('user_id', $user->id)->whereKey(strtolower($sourceId))->first();
            if ($source === null) {
                throw new WalletException('Cartera no encontrada.', 404);
            }
            if (! $source->is_active || $source->wallet_type === 'cash') {
                throw WalletException::field('wallet', 'La cartera de origen debe estar activa y no ser de Efectivo.');
            }
            if ($amountMinor <= 0 || $amountMinor > (int) config('flowt.max_amount_minor')) {
                throw WalletException::field('amount_minor', 'El importe debe ser mayor que cero y no superar el máximo por movimiento.');
            }
            if ($this->balances->forWallet($user->id, $source->id) < $amountMinor) {
                throw WalletException::field('amount_minor', 'Saldo insuficiente en la cartera de origen.');
            }
            $cash = Wallet::query()->where('user_id', $user->id)->where('wallet_type', 'cash')->where('is_active', true)
                ->where('currency', $source->currency)->orderBy('sort_order')->orderBy('id')->first()
                ?? $this->createWallet->execute($user, ['name' => 'Efectivo', 'wallet_type' => 'cash', 'currency' => $source->currency, 'allocation_type' => 'none']);

            $transaction = $this->post->execute($user->id, [
                'kind' => Transaction::KIND_TRANSFER, 'concept' => 'Retirada de efectivo: '.trim($concept), 'amount_minor' => $amountMinor,
                'occurred_at' => $occurredAt ?? now()->utc()->toISOString(),
                'entries' => [
                    ['wallet_id' => $source->id, 'amount_minor' => -$amountMinor],
                    ['wallet_id' => $cash->id, 'amount_minor' => $amountMinor],
                ],
            ]);
            app(TransactionChanges::class)->execute($transaction, 'created');

            return ['wallet' => $cash, 'transaction' => $transaction];
        });
    }
}
