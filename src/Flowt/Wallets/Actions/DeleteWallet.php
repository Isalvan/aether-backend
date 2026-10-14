<?php

namespace Flowt\Wallets\Actions;

use Flowt\Wallets\Exceptions\WalletException;
use Flowt\Wallets\Models\Wallet;
use Flowt\Wallets\WalletBalances;
use Flowt\Wallets\WalletDebts;
use Illuminate\Database\Eloquent\Collection;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;

class DeleteWallet
{
    public function __construct(private WalletMutation $mutation, private WalletBalances $balances, private RecordAuditEntry $audit, private WalletDebts $debts) {}

    public function execute(User $user, string $id): void
    {
        $this->mutation->execute($user, function (Collection $wallets) use ($user, $id): void {
            /** @var Collection<int, Wallet> $wallets */
            $wallet = $this->mutation->find($wallets, $id);
            if ($this->debts->involves($user->id, $wallet->id)) {
                throw new WalletException('Hay que saldar la deuda entre carteras antes de eliminarla.', 409);
            }
            if ($this->balances->hasHistory($wallet->id)) {
                throw new WalletException('La cartera tiene movimientos y no se puede eliminar. Puedes archivarla.', 409);
            }
            app(NotifyChange::class)->execute($user->id, 'flowt', 'wallets', 'deleted', [$wallet->id]);

            $wallet->delete();
            $this->mutation->normalizeOrder($wallets->reject(fn (Wallet $other): bool => $other->id === $id));
            $this->audit->execute('flowt.wallet.deleted', $user, $wallet);
        });
    }
}
