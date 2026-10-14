<?php

namespace Flowt\Wallets\Actions;

use Flowt\Transactions\Actions\PostTransaction;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\Exceptions\WalletException;
use Flowt\Wallets\Models\Wallet;
use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;

class ReconcileWallet
{
    public function __construct(private PostTransaction $post, private RecordAuditEntry $audit) {}

    public function execute(User $actor, string $walletId, int $delta): Transaction
    {
        return DB::transaction(function () use ($actor, $walletId, $delta): Transaction {
            $wallet = Wallet::query()->where('user_id', $actor->id)->whereKey($walletId)->lockForUpdate()->first();
            if ($wallet === null) {
                throw new WalletException('Cartera no encontrada.', 404);
            }
            if (! $wallet->is_active || $wallet->wallet_type === 'cash') {
                throw WalletException::field('wallet_id', 'Elige una cartera activa que no sea de efectivo.');
            }
            if ($delta === 0 || $delta < -(int) config('flowt.max_amount_minor') || $delta > (int) config('flowt.max_amount_minor')) {
                throw WalletException::field('delta_minor', 'El ajuste debe ser distinto de cero y estar dentro del límite admitido.');
            }
            $transaction = $this->post->execute($actor->id, [
                'kind' => Transaction::KIND_ADJUSTMENT, 'concept' => 'Ajuste para cuadrar con el banco',
                'amount_minor' => abs($delta), 'occurred_at' => now()->utc()->startOfSecond()->toISOString(),
                'entries' => [['wallet_id' => $wallet->id, 'amount_minor' => $delta, 'wallet_field' => 'wallet_id']],
            ], walletReconciliation: true);
            $this->audit->execute('flowt.wallet.reconciled', $actor, $wallet, ['transaction_id' => $transaction->id]);

            return $transaction;
        });
    }
}
