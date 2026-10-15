<?php

namespace Flowt\Wallets\Actions;

use Flowt\Wallets\Exceptions\WalletException;
use Flowt\Wallets\Models\Wallet;
use Illuminate\Database\Eloquent\Collection;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;

class ReorderWallets
{
    public function __construct(private WalletMutation $mutation) {}

    /** @param list<string> $ids */
    public function execute(User $user, array $ids): void
    {
        $this->mutation->execute($user, function (Collection $wallets) use ($ids): void {
            /** @var Collection<int, Wallet> $wallets */
            $active = $wallets->where('is_active', true)->modelKeys();
            if (count($ids) !== count(array_unique($ids)) || count($ids) !== count($active) ||
                array_diff($ids, $active) !== [] || array_diff($active, $ids) !== []) {
                throw WalletException::field('wallet_ids', 'Incluye todas las carteras activas de tu cuenta, sin repetir.');
            }
            foreach ($ids as $order => $id) {
                $wallet = $this->mutation->find($wallets, $id);
                $wallet->update(['sort_order' => $order]);
                app(NotifyChange::class)->execute($wallet->user_id, 'flowt', 'wallets', 'updated', [$wallet->id]);
            }
        });
    }
}
